<?php

namespace App\Jobs;

use App\Exceptions\MessengerDeferredException;
use App\Models\OutreachReplyDraft;
use App\Services\Offers\ReplyDraftService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;

class SendAutoReplyJob implements ShouldQueue
{
    use Queueable;

    /** Ожидание лимита не расходует попытки (см. retryUntil), настоящих ошибок допускается две. */
    public int $maxExceptions = 2;

    public function __construct(public int $draftId, public bool $handoff)
    {
        $this->afterCommit();
    }

    public function retryUntil(): Carbon
    {
        return now()->addDay();
    }

    public function handle(ReplyDraftService $drafts): void
    {
        $draft = OutreachReplyDraft::query()->find($this->draftId);
        if ($draft === null) {
            return;
        }

        try {
            $drafts->sendAuto($draft, $this->handoff);
        } catch (MessengerDeferredException $e) {
            $this->release($e->retryAfter + random_int(5, 30));
        }
    }
}
