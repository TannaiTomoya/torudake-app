<?php

namespace App\Services\Slack;

use App\Jobs\ImportSlackFile;
use App\Jobs\RecheckSlackAttachment;
use App\Jobs\ReplyToSlack;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\SlackConnection;
use App\Models\SlackLink;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

final class SlackIntake
{
    public function __construct(private readonly SlackAccess $access) {}

    public function receive(#[SensitiveParameter] Request $request): Response
    {
        $times = $request->headers->all('x-slack-request-timestamp');
        $signatures = $request->headers->all('x-slack-signature');
        if (count($times) !== 1 || count($signatures) !== 1 || ! preg_match('/\A[0-9]{10}\z/', $times[0] ?? '')
            || abs(now()->getTimestamp() - (int) $times[0]) > 300 || ! $request->isJson()) {
            return response()->noContent(401);
        }
        /** @var string $body */
        $body = $request->getContent();
        $connections = SlackConnection::query()->limit(2)->get();
        if ($connections->count() !== 1 || strlen($body) > 1048576) {
            return response()->noContent(401);
        }
        $connection = $connections->sole();
        $expected = 'v0='.hash_hmac('sha256', 'v0:'.$times[0].':'.$body, $connection->signing_secret);
        if (! hash_equals($expected, $signatures[0] ?? '')) {
            return response()->noContent(401);
        }
        $payload = json_decode($body, true, 32);
        if (! is_array($payload)) {
            return response()->noContent(400);
        }

        return DB::transaction(function () use ($connection, $payload): Response {
            $current = $this->access->current($connection->id);
            if (! $current) {
                return response()->noContent(401);
            }
            if (($payload['type'] ?? null) === 'url_verification') {
                $challenge = $payload['challenge'] ?? null;

                return is_string($challenge) && strlen($challenge) <= 512
                    ? response($challenge, 200, ['Content-Type' => 'text/plain']) : response()->noContent(400);
            }
            $this->receiveDm($current, $payload);

            return response('');
        }, 3);
    }

    /** @param array<mixed> $payload */
    private function receiveDm(SlackConnection $connection, #[SensitiveParameter] array $payload): void
    {
        $event = $payload['event'] ?? null;
        $id = $payload['event_id'] ?? null;
        $at = $payload['event_time'] ?? null;
        $ts = $event['ts'] ?? null;
        // 配信が遅れた旧DMを、新しい接続や提出者名義に付け替えない。
        if (! is_string($ts) || ! preg_match('/\A[0-9]{10}\.[0-9]{1,6}\z/', $ts) || ! is_int($at)) {
            return;
        }
        $posted = (int) $ts;
        if (($payload['type'] ?? null) !== 'event_callback' || ! is_array($event)
            || ($payload['team_id'] ?? null) !== $connection->team_id
            || ($payload['api_app_id'] ?? null) !== $connection->app_id
            || ($payload['is_ext_shared_channel'] ?? false) !== false
            || ($event['is_ext_shared_channel'] ?? false) !== false
            || ! SlackFirstShare::sameTeam($event, $connection->team_id)
            || ! is_string($id) || ! preg_match('/\AEv[A-Za-z0-9]{1,64}\z/', $id)
            || $posted > now()->getTimestamp() + 300 || min($posted, $at) < ($connection->created_at?->getTimestamp() ?? PHP_INT_MAX) || $at > now()->getTimestamp() + 300
            || ($event['type'] ?? null) !== 'message' || ($event['channel_type'] ?? null) !== 'im'
            || ! in_array($event['subtype'] ?? null, [null, 'file_share'], true)
            || ! self::humanMessage($event)) {
            return;
        }
        $auth = $payload['authorizations'][0] ?? null;
        if (! is_array($auth) || ($auth['is_bot'] ?? null) !== true || ($auth['user_id'] ?? null) !== $connection->bot_user_id
            || ($auth['team_id'] ?? null) !== $connection->team_id) {
            return;
        }
        $sender = $event['user'] ?? null;
        $channel = $event['channel'] ?? null;
        if (! is_string($sender) || ! preg_match('/\A[UW][A-Z0-9]{1,39}\z/', $sender) || $sender === $connection->bot_user_id
            || ! is_string($channel) || ! preg_match('/\AD[A-Z0-9]{1,39}\z/', $channel)) {
            return;
        }

        // 接続のロック内で処理する。DBキューへの投入も同じトランザクション。
        $digest = hash('sha256', $connection->team_id.'|'.$id);
        if (DB::table('slack_receipts')->where('digest', $digest)->lockForUpdate()->first()) {
            return;
        }
        DB::table('slack_receipts')->insert(['digest' => $digest, 'created_at' => now()]);
        $link = SlackLink::query()->where('connection_id', $connection->id)->where('slack_user_id', $sender)->lockForUpdate()->first();
        $files = $event['files'] ?? [];
        $text = is_string($event['text'] ?? null) ? trim($event['text']) : '';
        if (! $link && $files === [] && preg_match('/\ASL-[A-F0-9]{20}\z/', $text)) {
            $this->pair($connection, $sender, $channel, $text);

            return;
        }
        if (! $link || ! $this->access->submitter($connection, $link) || min($posted, $at) < ($link->updated_at?->getTimestamp() ?? PHP_INT_MAX)) {
            ReplyToSlack::dispatch($connection->id, $channel, '帳簿の「レシートを送る」→「Slackで送る」で連携と提出権限を確認し、コードだけをこのDMに送ってください。');

            return;
        }
        if ($files === [] && preg_match('/\A再確認[ 　]+p?([0-9]{10})([0-9]{6})\z/u', $text, $parts)) {
            $target = $parts[1].'.'.$parts[2];
            if (! self::withinWindow($connection, $link, $target) || strcmp($target, $ts) >= 0) {
                ReplyToSlack::dispatch($connection->id, $channel, '再確認は連携後に投稿した直近24時間の添付が対象です。投稿番号を確認してください。');

                return;
            }
            RecheckSlackAttachment::dispatch($connection->id, $link->id, $sender, $channel, $target);

            return;
        }
        if (! is_array($files) || ! array_is_list($files) || count($files) > 10 || $files === []) {
            ReplyToSlack::dispatch($connection->id, $channel, '連携済みです。写真かPDFを1回に10件まで、1件10MB以内で添付してください。');

            return;
        }
        self::enqueueFiles($connection, $link, $sender, $channel, $files, ($event['upload'] ?? true) === false ? $ts : null);
    }

    /** @param array<mixed> $message */
    public static function humanMessage(#[SensitiveParameter] array $message): bool
    {
        // 新規添付で空欄の識別子は未設定として扱う。所有者は files.info でも照合する。
        $empty = is_bool($message['upload'] ?? null) && ! empty($message['files']) ? [null, ''] : [null];

        return in_array($message['bot_id'] ?? null, $empty, true)
            && in_array($message['app_id'] ?? null, $empty, true)
            && ! isset($message['bot_profile']) && ! isset($message['edited'])
            && ($message['display_as_bot'] ?? false) === false && ($message['hidden'] ?? false) === false
            && (! array_key_exists('upload', $message) || $message['upload'] === true
                || ($message['upload'] === false && SlackFirstShare::candidate($message)))
            && ! isset($message['forwarded_message']) && ! isset($message['forwarded_from'])
            && empty($message['attachments']);
    }

    public static function withinWindow(SlackConnection $connection, SlackLink $link, string $ts): bool
    {
        $now = now()->getTimestamp();

        return preg_match('/\A[0-9]{10}\.[0-9]{6}\z/', $ts) === 1
            && (int) $ts > max($now - 86400, $connection->created_at?->getTimestamp() ?? PHP_INT_MAX,
                $link->updated_at?->getTimestamp() ?? PHP_INT_MAX)
            && (int) $ts <= $now;
    }

    /** @param array<mixed> $files */
    public static function enqueueFiles(SlackConnection $connection, SlackLink $link, string $sender, string $channel, #[SensitiveParameter] array $files, ?string $firstShareTs = null): void
    {
        $ids = [];
        foreach ($files as $file) {
            $fileId = is_array($file) ? ($file['id'] ?? null) : null;
            if (! is_string($fileId) || ! preg_match('/\AF[A-Z0-9]{1,39}\z/', $fileId)
                || (isset($file['user']) && $file['user'] !== $sender)
                || ! SlackFirstShare::sameTeam($file, $connection->team_id)) {
                ReplyToSlack::dispatch($connection->id, $channel, '受付できません。ご自身の写真かPDFを添付してください。');

                return;
            }
            $share = null;
            if ($firstShareTs !== null) {
                $share = new SlackFirstShare($channel, $firstShareTs, $file['created']);
                if (! $share->validFor($connection, $link, $channel)) {
                    ReplyToSlack::dispatch($connection->id, $channel, '受付できません。連携後に端末から新しく添付し、5分以内に送信してください。');

                    return;
                }
                if (! $share->samePost($file, $connection->team_id, $sender, allowOmission: true)) {
                    ReplyToSlack::dispatch($connection->id, $channel, 'このDMだけへの新規添付と確認できませんでした。');

                    return;
                }
            }
            $ids[$fileId] = $share;
        }
        foreach ($ids as $fileId => $share) {
            ImportSlackFile::dispatch($connection->id, $link->id, $sender, $channel, $fileId, $share);
        }
    }

    private function pair(SlackConnection $connection, string $sender, string $channel, #[SensitiveParameter] string $code): void
    {
        $link = SlackLink::query()->where('connection_id', $connection->id)->whereNull('slack_user_id')
            ->where('code_digest', hash('sha256', $code))->where('expires_at', '>', now())->lockForUpdate()->first();
        if (! $link || ! ($user = $this->access->submitter($connection, $link))) {
            ReplyToSlack::dispatch($connection->id, $channel, '連携できません。帳簿でコードを再発行してお試しください。');

            return;
        }
        $link->code_digest = null;
        $link->expires_at = null;
        $link->slack_user_id = $sender;
        $link->save();
        AuditLog::record($user, 'slack.linked', $link, company: Company::query()->findOrFail($connection->company_id));
        ReplyToSlack::dispatch($connection->id, $channel, '連携が完了しました。このDMに写真かPDFを添付してください。');
    }
}
