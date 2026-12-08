<?php

namespace App\Console\Commands;

use App\Services\Offers\OutreachChainRunner;
use Illuminate\Console\Command;

class RunOutreachChains extends Command
{
    protected $signature = 'outreach:run-chains {--seconds=55}';

    protected $description = 'Один проход цепочек КП: email и по одному сообщению в мессенджер с паузой';

    public function handle(OutreachChainRunner $runner): int
    {
        $budget = max(1, (int) $this->option('seconds'));
        $deadline = now()->addSeconds($budget);

        while (now()->lessThan($deadline)) {
            $result = $runner->runOnce();
            if (($result['sent'] ?? 0) > 0) {
                continue;
            }

            $reason = $result['reason'] ?? null;
            if ($reason === 'spacing') {
                $until = $runner->spacingUntil();
                if ($until === null || $until->greaterThanOrEqualTo($deadline)) {
                    break;
                }
                $sleep = (int) now()->diffInSeconds($until);
                if ($sleep > 0) {
                    sleep(min($sleep, (int) now()->diffInSeconds($deadline)));
                }

                continue;
            }

            break;
        }

        return self::SUCCESS;
    }
}
