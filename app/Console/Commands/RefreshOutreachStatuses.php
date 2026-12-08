<?php

namespace App\Console\Commands;

use App\Models\Clinic;
use App\Services\Offers\ClinicOutreachStatusResolver;
use App\Support\OutreachStatus;
use Illuminate\Console\Command;

class RefreshOutreachStatuses extends Command
{
    protected $signature = 'outreach:refresh-statuses {--clinic=* : ID клиник} {--only-active : только клиники с получателями кампаний}';

    protected $description = 'Пересчитать статус outreach по клиникам';

    public function handle(ClinicOutreachStatusResolver $resolver): int
    {
        $ids = array_filter(array_map('intval', (array) $this->option('clinic')));
        $counts = array_fill_keys(array_keys(OutreachStatus::labels()), 0);

        $query = Clinic::query()->orderBy('id');
        if ($ids !== []) {
            $query->whereIn('id', $ids);
        }
        if ($this->option('only-active')) {
            $query->whereHas('campaignRecipients');
        }

        $query->chunkById(500, function ($clinics) use ($resolver, &$counts): void {
            foreach ($clinics as $clinic) {
                $status = $resolver->refresh($clinic);
                $counts[$status] = ($counts[$status] ?? 0) + 1;
            }
        });

        foreach (OutreachStatus::labels() as $code => $label) {
            $this->line(sprintf('%s: %d', $label, $counts[$code] ?? 0));
        }

        return self::SUCCESS;
    }
}
