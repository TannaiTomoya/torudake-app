<?php

namespace App\Jobs;

use App\Services\Slack\SlackFirstShare;
use App\Services\Slack\SlackSubmission;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

final class ImportSlackFile implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $timeout = 60;

    /** @var list<int> */
    public array $backoff = [5, 35, 120];

    public function __construct(
        private readonly string $connectionId,
        private readonly string $linkId,
        private readonly string $sender,
        private readonly string $channel,
        private readonly string $fileId,
        private readonly ?SlackFirstShare $firstShare = null,
    ) {}

    public function handle(SlackSubmission $submission): void
    {
        try {
            $submission->receive($this->connectionId, $this->linkId, $this->sender, $this->channel, $this->fileId, $this->firstShare ?? null);
        } catch (Throwable) {
            throw new RuntimeException('帳票受付の処理を完了できませんでした。');
        }
    }

    public function failed(?Throwable $exception): void
    {
        ReplyToSlack::dispatch($this->connectionId, $this->channel, '受付を確認できませんでした。しばらくしてから同じファイルを再送してください。');
    }
}
