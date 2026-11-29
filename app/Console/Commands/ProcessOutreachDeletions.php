<?php

namespace App\Console\Commands;

use App\Models\Clinic;
use App\Models\DeletionRequest;
use App\Services\Offers\OptOutService;
use Illuminate\Console\Command;

class ProcessOutreachDeletions extends Command
{
    protected $signature = 'outreach:process-deletions';

    protected $description = 'Выполнить отложенные запросы на удаление клиник без владельца';

    public function handle(OptOutService $optOut): int
    {
        DeletionRequest::query()
            ->where('status', 'pending')
            ->where('execute_after', '<=', now())
            ->whereHas('clinic', fn ($q) => $q->ownerless())
            ->orderBy('id')
            ->each(function (DeletionRequest $request) use ($optOut): void {
                $clinic = $request->clinic;
                if ($clinic === null) {
                    $request->update(['status' => 'done', 'executed_at' => now(), 'result_note' => 'Клиника уже удалена']);

                    return;
                }
                $optOut->executeDeletion($request, null);
            });

        return self::SUCCESS;
    }
}
