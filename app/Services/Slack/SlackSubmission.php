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

    /** @return array{SlackConnection,User}|null */
    private function identity(string $connectionId, string $linkId, string $sender): ?array
    {
        $connection = $this->access->current($connectionId);
        if (! $connection) {
            return null;
        }
        $link = SlackLink::query()->where('connection_id', $connectionId)->whereKey($linkId)
            ->where('slack_user_id', $sender)->lockForUpdate()->first();
        $user = $link ? $this->access->submitter($connection, $link) : null;

        return $user ? [$connection, $user] : null;
    }
}
