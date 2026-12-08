<?php

namespace App\Jobs;

use App\Models\Clinic;
use App\Services\Offers\ClinicContactCheck;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class CheckOutreachContactsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    private const MAX_INLINE_WAIT = 60;

    /** @param  list<int>  $clinicIds */
    public function __construct(public array $clinicIds)
    {
        $this->afterCommit();
    }

    public function handle(ClinicContactCheck $checker): void
    {
        foreach ($this->clinicIds as $clinicId) {
            $clinic = Clinic::query()->find($clinicId);
            if ($clinic === null) {
                continue;
            }

            do {
                $result = $checker->check($clinic);
                if ($result['paused'] && $result['wait'] <= self::MAX_INLINE_WAIT) {
                    sleep(max(1, $result['wait']));
                }
            } while ($result['paused'] && $result['wait'] <= self::MAX_INLINE_WAIT);

            if ($result['paused']) {
                $checker->logDailyLimit("остановка по лимиту на клинике {$clinicId}, ждать {$result['wait']} с");

                return;
            }
        }
    }
}
