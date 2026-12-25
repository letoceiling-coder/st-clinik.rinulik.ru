<?php

namespace App\Jobs;

use App\Models\OutreachReplyDraft;
use App\Services\Offers\ReplyDraftService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class GenerateReplyDraftJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    /** Дольше таймаута запроса к модели, чтобы задача не оборвалась раньше него. */
    public int $timeout = 150;

    public function __construct(public int $draftId, public bool $auto = false)
    {
        $this->afterCommit();
    }

    public function handle(ReplyDraftService $drafts): void
    {
        $draft = OutreachReplyDraft::query()->find($this->draftId);
        if ($draft === null || $draft->status !== OutreachReplyDraft::PENDING) {
            return;
        }

        $drafts->generate($draft, $this->auto);
    }
}
