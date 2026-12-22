<?php

namespace App\Jobs;

use App\Services\Slack\SlackAccess;
use App\Services\Slack\SlackClient;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

final class ReplyToSlack implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $timeout = 20;

    /** @var list<int> */
    public array $backoff = [3, 30, 90];

    public function __construct(
        private readonly string $connectionId,
        private readonly string $channel,
        private readonly string $message,
    ) {}

    public function handle(SlackAccess $access, SlackClient $client): void
    {
        $connection = DB::transaction(fn () => $access->current($this->connectionId));
        if ($connection) {
            $client->reply($connection->bot_token, $this->channel, $this->message);
        }
    }
}
