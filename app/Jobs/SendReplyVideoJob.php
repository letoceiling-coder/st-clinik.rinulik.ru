<?php

namespace App\Jobs;

use App\Exceptions\MessengerDeferredException;
use App\Services\Offers\ReplyVideoSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;

class SendReplyVideoJob implements ShouldQueue
{
    use Queueable;

    /** Ожидание лимита не расходует попытки (см. retryUntil), настоящих ошибок допускается три. */
    public int $maxExceptions = 3;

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

    public function retryUntil(): Carbon
    {
        return now()->addDays(3);
    }

    public function handle(ReplyVideoSender $sender): void
    {
        try {
            $sender->send($this->clinicId, $this->offerId, $this->channel, $this->to, $this->recipientId, $this->isTest);
        } catch (MessengerDeferredException $e) {
            $this->release($e->retryAfter + random_int(5, 60));
        }
    }
}
