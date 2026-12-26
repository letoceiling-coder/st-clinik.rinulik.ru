<?php

namespace App\Console\Commands;

use App\Services\Offers\OutreachWatchdog;
use Illuminate\Console\Command;

class WatchOutreach extends Command
{
    protected $signature = 'outreach:watch';

    protected $description = 'Сообщает суперадминам о клиниках без ответа, отключённых каналах и сбоях отправки';

    public function handle(OutreachWatchdog $watchdog): int
    {
        $this->info('Сигналов: '.$watchdog->run());

        return self::SUCCESS;
    }
}
