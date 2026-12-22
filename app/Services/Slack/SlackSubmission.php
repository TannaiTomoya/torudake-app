<?php

namespace App\Services\Slack;

use App\Jobs\ReplyToSlack;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\OfficeTask;
use App\Models\SlackConnection;
use App\Models\SlackLink;
use App\Models\User;
use App\Services\SubmitEvidence;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

final class SlackSubmission
{
    public function __construct(
        private readonly SlackAccess $access,
        private readonly SlackClient $client,
        private readonly SubmitEvidence $submit,
    ) {}

    public function receive(string $connectionId, string $linkId, string $sender, string $channel, string $fileId): void
    {
        $identity = DB::transaction(fn () => $this->identity($connectionId, $linkId, $sender));
        if (! $identity) {
            return;
        }
        [$connection] = $identity;
        // Slackへの通信中はロックを保持しない。取得後にも本人・所属・世代を再照合。
        $file = $this->client->download($connection->bot_token, $connection->team_id, $sender, $fileId);
        if (! $file) {
            ReplyToSlack::dispatch($connectionId, $channel, '受付できませんでした。ご自身のJPEG・PNG・WebP・PDFを1件10MB以内で送ってください。');

            return;
        }
        try {
            DB::transaction(function () use ($connectionId, $linkId, $sender, $channel, $file): void {
                $identity = $this->identity($connectionId, $linkId, $sender);
                if (! $identity) {
                    return;
                }
                [$connection,$user] = $identity;
                $company = Company::query()->findOrFail($connection->company_id);
                $result = $this->submit->submit($company, $user, $file);
                if ($result->duplicate) {
                    ReplyToSlack::dispatch($connectionId, $channel, '同じファイルは受付済みです。重複登録しませんでした。');

                    return;
                }
                $task = new OfficeTask;
                $source = $result->source ?? throw new \LogicException('原資料がありません。');
                $task->slack_source_id = $source->id;
                $task->board = 'accounting';
                $task->kind = 'document';
                $task->status = 'todo';
                $task->title = 'Slackからの帳票 '.now('Asia/Tokyo')->format('Y年m月d日 H:i:s');
                $task->next_step = '原資料とAIの下書きを確認し、仕訳を保存する';
                $company->officeTasks()->save($task);
                AuditLog::record(null, 'office_task.slack_intake', $task);
                ReplyToSlack::dispatch($connectionId, $channel, '帳票を1件受け付けました。経理の確認待ちです。');
            });
        } finally {
            unlink($file->getPathname());
        }
    }

    public function recheck(string $connectionId, string $linkId, string $sender, string $channel, string $target): void
    {
        $identity = DB::transaction(fn () => $this->identity($connectionId, $linkId, $sender, $target));
        if (! $identity) {
            return;
        }
        // 同一DMの1投稿だけを照合する。通信中はロックを保持しない。
        $message = $this->client->attachmentMessage($identity[0]->bot_token, $channel, $target);
        DB::transaction(function () use ($connectionId, $linkId, $sender, $channel, $target, $message): void {
            $identity = $this->identity($connectionId, $linkId, $sender, $target);
            if (! $identity) {
                return;
            }
            [$connection, , $link] = $identity;
            if (! $message || ($message['user'] ?? null) !== $sender
                || ($message['channel'] ?? $channel) !== $channel
                || ($message['channel_type'] ?? 'im') !== 'im'
                || ($message['is_ext_shared_channel'] ?? false) !== false
                || ! $this->sameTeam($message, $connection->team_id)) {
                ReplyToSlack::dispatch($connectionId, $channel, '再確認できません。このDMにご自身が送った投稿の番号を確認してください。');

                return;
            }
            $files = $message['files'] ?? null;
            if (($message['upload'] ?? null) === false) {
                ReplyToSlack::dispatch($connectionId, $channel, '再確認ではSlackが再共有と判定した添付を受け付けられません。端末から新しく添付してください。');

                return;
            }
            if (($message['upload'] ?? null) !== true) {
                ReplyToSlack::dispatch($connectionId, $channel, '再確認では新規アップロードの印を確認できませんでした。端末から新しく添付してください。');

                return;
            }
            if (($message['type'] ?? null) !== 'message' || ! in_array($message['subtype'] ?? null, [null, 'file_share'], true)
                || ! SlackIntake::humanMessage($message) || ! is_array($files) || ! array_is_list($files)
                || $files === [] || count($files) > 10) {
                ReplyToSlack::dispatch($connectionId, $channel, '再確認は編集・転送していない、写真かPDFを新規添付した投稿が対象です。');

                return;
            }
            foreach ($files as $file) {
                $created = is_array($file) ? ($file['created'] ?? null) : null;
                if (! is_array($file) || ($file['user'] ?? null) !== $sender || ! $this->sameTeam($file, $connection->team_id)
                    || ! is_int($created) || ! SlackIntake::withinWindow($connection, $link, $created.'.000000')
                    || $created > (int) $target + 5 || $created < (int) $target - 300) {
                    ReplyToSlack::dispatch($connectionId, $channel, '再確認で本人の新規添付と照合できませんでした。連携後に新しく添付した写真かPDFをご確認ください。');

                    return;
                }
            }
            SlackIntake::enqueueFiles($connection, $link, $sender, $channel, $files);
        });
    }

    /** @param array<mixed> $record */
    private function sameTeam(#[SensitiveParameter] array $record, string $team): bool
    {
        foreach (['team', 'team_id', 'source_team', 'user_team'] as $key) {
            if (array_key_exists($key, $record) && $record[$key] !== $team) {
                return false;
            }
        }

        return true;
    }

    /** @return array{SlackConnection,User,SlackLink}|null */
    private function identity(string $connectionId, string $linkId, string $sender, ?string $target = null): ?array
    {
        $connection = $this->access->current($connectionId);
        if (! $connection) {
            return null;
        }
        $link = SlackLink::query()->where('connection_id', $connectionId)->whereKey($linkId)
            ->where('slack_user_id', $sender)->lockForUpdate()->first();
        if (! $link || ($target !== null && ! SlackIntake::withinWindow($connection, $link, $target))) {
            return null;
        }
        $user = $this->access->submitter($connection, $link);
        if (! $user) {
            return null;
        }

        return [$connection, $user, $link];
    }
}
