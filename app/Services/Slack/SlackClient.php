<?php

namespace App\Services\Slack;

use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use SensitiveParameter;
use Throwable;

final class SlackClient
{
    private const MAX_BYTES = 10 * 1024 * 1024;

    /** @return array{team_id:string, bot_id:string, user_id:string}|null */
    public function identify(#[SensitiveParameter] string $token): ?array
    {
        if (! preg_match('/\Axoxb-[A-Za-z0-9_-]+\z/', $token)) {
            return null;
        }

        $response = $this->api($token, 'auth.test');
        if ($response === null) {
            return null;
        }

        $scopes = array_map('trim', explode(',', $response->header('x-oauth-scopes')));
        sort($scopes);
        if ($scopes !== ['chat:write', 'files:read', 'im:history']) {
            return null;
        }

        $team = $response->json('team_id');
        $bot = $response->json('bot_id');
        $user = $response->json('user_id');
        if (! is_string($team) || ! preg_match('/\AT[A-Z0-9]+\z/', $team)
            || ! is_string($bot) || ! preg_match('/\AB[A-Z0-9]+\z/', $bot)
            || ! is_string($user) || ! preg_match('/\A[UW][A-Z0-9]+\z/', $user)) {
            return null;
        }

        return ['team_id' => $team, 'bot_id' => $bot, 'user_id' => $user];
    }

    /** 受信イベント中のURLは使わない。成功時の一時ファイルは呼び出し側がfinallyで削除する。 */
    public function download(#[SensitiveParameter] string $token, string $team, string $sender, string $fileId): ?UploadedFile
    {
        if (! preg_match('/\AT[A-Z0-9]+\z/', $team)
            || ! preg_match('/\A[UW][A-Z0-9]+\z/', $sender)
            || ! preg_match('/\AF[A-Z0-9]+\z/', $fileId)) {
            return null;
        }

        $file = $this->api($token, 'files.info', ['file' => $fileId])?->json('file');
        if (! is_array($file)
            || ($file['id'] ?? null) !== $fileId
            || ($file['user'] ?? null) !== $sender
            || isset($file['bot_id'])
            || ($file['mode'] ?? null) !== 'hosted'
            || ($file['is_external'] ?? null) !== false
            || ($file['file_access'] ?? 'visible') !== 'visible') {
            return null;
        }
        foreach (['user_team', 'source_team', 'team_id', 'team'] as $field) {
            if (array_key_exists($field, $file) && $file[$field] !== $team) {
                return null;
            }
        }

        $size = $file['size'] ?? null;
        $url = $file['url_private_download'] ?? $file['url_private'] ?? null;
        if (! is_int($size) || $size < 1 || $size > self::MAX_BYTES
            || ! is_string($url) || ! $this->privateUrl($url, $team, $fileId)) {
            return null;
        }

        $bytes = $this->read($token, $url, $size);
        if ($bytes === null || ! $this->supported($bytes)) {
            return null;
        }

        // tempnam は権限0600で作成。Slackのファイル名は永続化しない。
        $path = tempnam(sys_get_temp_dir(), 'receipt-');
        if ($path === false) {
            throw new RuntimeException('添付を一時保存できません。');
        }

        try {
            if (file_put_contents($path, $bytes) !== $size) {
                throw new RuntimeException('添付を一時保存できません。');
            }

            return new UploadedFile($path, 'receipt', test: true);
        } catch (Throwable $e) {
            unlink($path);

            throw $e;
        }
    }

    public function reply(#[SensitiveParameter] string $token, string $channel, string $text): void
    {
        if (! preg_match('/\AD[A-Z0-9]+\z/', $channel)
            || $this->api($token, 'chat.postMessage', [
                'channel' => $channel,
                'text' => $text,
                'mrkdwn' => false,
                'unfurl_links' => false,
                'unfurl_media' => false,
            ]) === null) {
            throw new RuntimeException('SlackのDMに返信できません。');
        }
    }

    /**
     * 署名済みの本人DMで指定した時刻の1投稿に限定する。
     *
     * @return array<mixed>|null
     */
    public function attachmentMessage(#[SensitiveParameter] string $token, string $channel, string $ts): ?array
    {
        if (! preg_match('/\AD[A-Z0-9]{1,39}\z/', $channel) || ! preg_match('/\A[0-9]{10}\.[0-9]{6}\z/', $ts)) {
            return null;
        }
        $messages = $this->api($token, 'conversations.history', [
            'channel' => $channel, 'oldest' => $ts, 'latest' => $ts, 'inclusive' => 'true', 'limit' => '1',
        ])?->json('messages');
        if (! is_array($messages) || count($messages) !== 1 || ! is_array($messages[0] ?? null)
            || ($messages[0]['ts'] ?? null) !== $ts) {
            return null;
        }
        $message = $messages[0];
        unset($message['text'], $message['blocks']);

        return $message;
    }

    private function client(#[SensitiveParameter] string $token): PendingRequest
    {
        return Http::withToken($token)->withoutRedirecting()->connectTimeout(4)->timeout(10);
    }

    /** @param array<string, string|bool> $data */
    private function api(#[SensitiveParameter] string $token, string $method, array $data = []): ?Response
    {
        $url = 'https://slack.com/api/'.$method;
        $request = $this->client($token)->acceptJson();
        try {
            $response = match ($method) {
                'files.info', 'conversations.history' => $request->get($url, $data),
                'auth.test' => $request->asForm()->post($url),
                default => $request->post($url, $data),
            };
        } catch (Throwable) {
            // HTTP例外のリクエストや応答をキューの失敗記録に残さない。
            throw new RuntimeException('Slackと通信できません。');
        }

        if ($response->status() === 429 || $response->serverError()
            || in_array($response->json('error'), ['ratelimited', 'internal_error', 'service_unavailable', 'request_timeout'], true)) {
            throw new RuntimeException('Slackが一時的に利用できません。');
        }

        return $response->ok() && $response->json('ok') === true ? $response : null;
    }

    private function privateUrl(#[SensitiveParameter] string $url, string $team, string $fileId): bool
    {
        // 許可したホスト・組織とファイルの組だけにBearerを送る。パスの書き換えも拒む。
        $prefix = "https://files.slack.com/files-pri/{$team}-{$fileId}";
        if (! str_starts_with($url, $prefix)
            || ! preg_match('~\A(?:-[A-Za-z0-9_-]+)?/(?:download/)?([^/?#]+)(?:\?[^#]*)?\z~', substr($url, strlen($prefix)), $matches)) {
            return false;
        }

        $name = rawurldecode($matches[1]);

        return ! in_array($name, ['.', '..'], true) && ! preg_match('~[/\\\\\x00-\x1f\x7f]~', $name);
    }

    private function read(#[SensitiveParameter] string $token, #[SensitiveParameter] string $url, int $size): ?string
    {
        try {
            $response = $this->client($token)->timeout(20)
                ->withOptions(['stream' => true, 'read_timeout' => 10, 'decode_content' => false])
                ->get($url);
            if ($response->status() === 429 || $response->serverError()) {
                throw new RuntimeException;
            }
            if (! $response->ok()) {
                return null;
            }

            // Content-Length がない・偽っている場合も、申告サイズ+1バイトまでしか読まない。
            $bytes = Utils::copyToString($response->toPsrResponse()->getBody(), $size + 1);

            return strlen($bytes) === $size ? $bytes : null;
        } catch (Throwable) {
            throw new RuntimeException('Slackから添付を取得できません。');
        } finally {
            if (isset($response)) {
                $response->close();
            }
        }
    }

    private function supported(#[SensitiveParameter] string $bytes): bool
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if ($mime === 'application/pdf') {
            return str_starts_with($bytes, '%PDF-') && str_ends_with(rtrim($bytes), '%%EOF');
        }

        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            return false;
        }
        $image = @getimagesizefromstring($bytes);
        if ($image === false || $image[0] < 1 || $image[1] < 1 || $image['mime'] !== $mime) {
            return false;
        }

        return match ($mime) {
            'image/jpeg' => str_ends_with(rtrim($bytes), "\xff\xd9"),
            'image/png' => str_ends_with($bytes, "IEND\xaeB\x60\x82"),
            'image/webp' => substr($bytes, 4, 4) === pack('V', strlen($bytes) - 8),
        };
    }
}
