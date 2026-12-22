<?php

namespace App\Services\Slack;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\SlackConnection;
use App\Models\SlackLink;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SensitiveParameter;

final class SlackSettings
{
    public function __construct(private readonly SlackAccess $access, private readonly SlackClient $client) {}

    /** 保存成功時はnull。失敗時は入力値もSlackの生の応答も含まない案内を返す。 */
    public function configure(Company $company, string $app, #[SensitiveParameter] string $secret, #[SensitiveParameter] string $token, string $revision): ?string
    {
        DB::transaction(fn () => $this->access->actor($company, true));
        if (! preg_match('/\AA[A-Z0-9]{2,39}\z/', $app) || ! $this->access->matchesApp($app)) {
            return '専用アプリのApp IDが一致しません。Basic Information の App ID を確認してください。';
        }
        if (! preg_match('/\A[a-f0-9]{32}\z/', $secret)) {
            return 'Signing Secret の形式が違います。Basic Information の Signing Secret を確認してください。';
        }
        if (strlen($token) > 512 || ! str_starts_with($token, 'xoxb-')) {
            return 'OAuth & Permissions の Bot User OAuth Token を確認してください。';
        }
        try {
            $identity = $this->client->identify($token);
        } catch (RuntimeException) {
            return 'Slackと通信できませんでした。少し待ってから再度お試しください。';
        }
        if (! $identity) {
            return 'ボットの認証または権限の照合に失敗しました。Bot User OAuth Token と権限（chat:write、files:read、im:history）を確認してください。';
        }
        if (! $this->access->matches($identity['team_id'], $app)) {
            return 'ワークスペースが一致しません。会社の専用アプリのトークンを確認してください。';
        }

        DB::transaction(function () use ($company, $identity, $app, $secret, $token, $revision): void {
            [$owner] = $this->access->actor($company, true);
            // 新しい接続IDを発行し、古いコードと処理待ちの提出を引き継がない。
            $this->lockDisplayedConnection($company, $revision)?->delete();
            $connection = new SlackConnection;
            $connection->company_id = $company->id;
            $connection->team_id = $identity['team_id'];
            $connection->bot_user_id = $identity['user_id'];
            $connection->app_id = $app;
            $connection->signing_secret = $secret;
            $connection->bot_token = $token;
            if (! $connection->save() || ! $this->access->current($connection->id)) {
                abort(to_route('company.slack.setup', $company)->with('slack_setup_error', '保存結果を確認できなかったため、変更を取り消しました。'));
            }
            AuditLog::record($owner, 'slack.configured', $connection);
        });

        return null;
    }

    /** 再認証と会社の照合後に呼ぶ。フォームの値で接続を検索しない。 */
    private function lockDisplayedConnection(Company $company, string $revision): ?SlackConnection
    {
        $connection = SlackConnection::query()->where('company_id', $company->id)->lockForUpdate()->first();
        if (! hash_equals(SlackAccess::revision($connection), $revision)) {
            abort(to_route('company.slack.setup', $company)->with('slack_setup_error', '別の画面で接続情報が変更されました。現在の設定をご確認ください。'));
        }

        return $connection;
    }

    public function stop(Company $company, string $revision): void
    {
        DB::transaction(function () use ($company, $revision): void {
            [$owner] = $this->access->actor($company, true);
            $connection = $this->lockDisplayedConnection($company, $revision);
            if ($connection) {
                AuditLog::record($owner, 'slack.stopped', $connection);
                $connection->delete();
            }
        });
    }

    public function issue(Company $company): ?string
    {
        return DB::transaction(function () use ($company): ?string {
            [$user,$membership] = $this->access->actor($company);
            $connection = $this->access->current();
            if (! $connection) {
                return null;
            }
            $link = SlackLink::query()->where('connection_id', $connection->id)->where('membership_id', $membership->id)
                ->lockForUpdate()->first() ?? new SlackLink;
            if ($link->slack_user_id !== null) {
                return null;
            }
            $code = 'SL-'.strtoupper(bin2hex(random_bytes(10)));
            $link->connection_id = $connection->id;
            $link->membership_id = $membership->id;
            $link->code_digest = hash('sha256', $code);
            $link->expires_at = now()->addMinutes(5);
            $link->save();
            AuditLog::record($user, 'slack.code_issued', $link, company: $company);

            return $code;
        });
    }

    public function unlink(Company $company): void
    {
        DB::transaction(function () use ($company): void {
            [$user,$membership] = $this->access->actor($company);
            $connection = $this->access->current();
            if (! $connection) {
                return;
            }
            $link = SlackLink::query()->where('connection_id', $connection->id)
                ->where('membership_id', $membership->id)->lockForUpdate()->first();
            if ($link) {
                $link->delete();
                AuditLog::record($user, 'slack.unlinked', $link, company: $company);
            }
        });
    }
}
