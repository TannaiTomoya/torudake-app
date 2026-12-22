<?php

namespace App\Services\Slack;

use App\Models\SlackConnection;
use App\Models\SlackLink;
use SensitiveParameter;

/** アップロードと送信に時間差のある添付。暗号化ジョブには本文やURLを渡さない。 */
final readonly class SlackFirstShare
{
    public function __construct(
        public string $channel,
        public string $posted,
        public int $created,
    ) {}

    /** @param array<mixed> $message */
    public static function candidate(#[SensitiveParameter] array $message): bool
    {
        $files = $message['files'] ?? null;
        if (! is_array($files) || ! array_is_list($files) || ! $files || count($files) > 10) {
            return false;
        }
        foreach ($files as $file) {
            if (! is_array($file) || ($file['mode'] ?? null) !== 'hosted' || ($file['is_external'] ?? null) !== false
                || ($file['user'] ?? null) !== ($message['user'] ?? null) || ! is_int($file['created'] ?? null)
                || ! self::privateFile($file, false)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<mixed> $record */
    public static function sameTeam(#[SensitiveParameter] array $record, string $team): bool
    {
        foreach (['team', 'team_id', 'source_team', 'user_team'] as $key) {
            if (array_key_exists($key, $record) && $record[$key] !== $team) {
                return false;
            }
        }

        return ! array_key_exists('teams_shared_with', $record)
            || in_array($record['teams_shared_with'], [[], [$team]], true);
    }

    public function validFor(SlackConnection $connection, SlackLink $link, string $channel): bool
    {
        return $channel === $this->channel && preg_match('/\AD[A-Z0-9]{1,39}\z/', $channel) === 1
            && SlackIntake::withinWindow($connection, $link, $this->posted)
            && $this->created > max($connection->created_at?->getTimestamp() ?? PHP_INT_MAX, $link->updated_at?->getTimestamp() ?? PHP_INT_MAX)
            && $this->created <= (int) $this->posted && $this->created >= (int) $this->posted - 300;
    }

    /**
     * files.info の共有記録で元のDMの投稿時刻まで一致させる。
     *
     * @param  array<mixed>  $file
     */
    public function matches(#[SensitiveParameter] array $file, string $team, string $sender): bool
    {
        if (($file['created'] ?? null) !== $this->created || ! self::privateFile($file, true)
            || ($file['is_public'] ?? null) !== false || ($file['public_url_shared'] ?? null) !== false) {
            return false;
        }

        return $this->samePost($file, $team, $sender);
    }

    /** @param array<mixed> $file */
    public function samePost(#[SensitiveParameter] array $file, string $team, string $sender, bool $allowOmission = false): bool
    {
        if (! in_array($file['ims'] ?? [], [[], [$this->channel]], true)
            || ($file['share_user_id'] ?? $sender) !== $sender) {
            return false;
        }
        $shares = $file['shares'] ?? null;
        if ($allowOmission && ($shares === null || $shares === [])) {
            return true;
        }
        if (! is_array($shares) || array_diff(array_keys($shares), ['private', 'public'])
            || ($shares['public'] ?? []) !== [] || ! is_array($shares['private'] ?? null)
            || array_keys($shares['private']) !== [$this->channel]) {
            return false;
        }
        $posts = $shares['private'][$this->channel];
        if (! is_array($posts) || array_keys($posts) !== [0] || ! is_array($posts[0])) {
            return false;
        }
        $share = $posts[0];

        return ($share['ts'] ?? null) === $this->posted
            && ($share['team_id'] ?? $team) === $team
            && ($share['share_user_id'] ?? $sender) === $sender;
    }

    /** @param array<mixed> $file */
    private static function privateFile(#[SensitiveParameter] array $file, bool $fromInfo): bool
    {
        // 通知の共有記録は省略されることがある。files.info の完全な記録だけを根拠にする。
        $flags = ['is_public', 'public_url_shared', 'has_more_shares', 'display_as_bot'];
        if ($fromInfo) {
            $flags[] = 'skipped_shares';
        }
        foreach ($flags as $flag) {
            if (array_key_exists($flag, $file) && $file[$flag] !== false) {
                return false;
            }
        }
        foreach (['channels', 'groups', 'external_workspaces_with_read_access'] as $key) {
            if (array_key_exists($key, $file) && $file[$key] !== []) {
                return false;
            }
        }

        return ! isset($file['bot_id']) && ! isset($file['bot_profile'])
            && ($file['private_channels_with_file_access_count'] ?? 0) === 0
            && ($file['private_external_workspaces_with_read_access_count'] ?? 0) === 0;
    }
}
