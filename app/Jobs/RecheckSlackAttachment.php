<?php

namespace App\Jobs;

use App\Services\Slack\SlackSubmission;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

final class RecheckSlackAttachment implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    /** @var list<int> */
    public array $backoff = [10, 65];

    public function __construct(
        private readonly string $connectionId,
        private readonly string $linkId,
        private readonly string $sender,
        private readonly string $channel,
        private readonly string $target,
    ) {}

    public function handle(SlackSubmission $submission): void
    {
        try {
            $submission->recheck($this->connectionId, $this->linkId, $this->sender, $this->channel, $this->target);
        } catch (Throwable) {
            throw new RuntimeException('Slackの投稿を再確認できませんでした。');
        }
    }

    public function failed(?Throwable $exception): void
    {
        ReplyToSlack::dispatch($this->connectionId, $this->channel, 'Slackと通信できず、添付を再確認できませんでした。');
    }
}
