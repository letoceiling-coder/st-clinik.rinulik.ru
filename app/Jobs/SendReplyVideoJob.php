<?php

namespace App\Jobs;

use App\Services\Offers\ReplyVideoSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendReplyVideoJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [120, 600];

    public function __construct(
        public int $clinicId,
        public ?int $offerId,
        public string $channel,
        public string $to,
        public ?int $recipientId,
        public bool $isTest,
    ) {
        $this->afterCommit();
    }

    public function handle(ReplyVideoSender $sender): void
    {
        $sender->send($this->clinicId, $this->offerId, $this->channel, $this->to, $this->recipientId, $this->isTest);
    }
}
