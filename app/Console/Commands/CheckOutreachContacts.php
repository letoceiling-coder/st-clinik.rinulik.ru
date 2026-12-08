<?php

namespace App\Console\Commands;

use App\Models\City;
use App\Models\Clinic;
use App\Models\OrganizationContact;
use App\Models\Region;
use App\Services\Offers\ClinicContactCheck;
use Illuminate\Console\Command;

class CheckOutreachContacts extends Command
{
    protected $signature = 'outreach:check-contacts
                            {--city=* : city slug or id}
                            {--region=* : region slug or id}
                            {--clinic=* : clinic id}
                            {--limit=50}
                            {--channels=telegram,whatsapp,max}';

    /** Короткие паузы между проверками выжидаем; дневной лимит останавливает команду. */
    private const MAX_INLINE_WAIT = 60;

    protected $description = 'Проверяет контакты клиник для outreach (без отправки сообщений)';

    public function handle(ClinicContactCheck $checker): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $query = Clinic::query()
            ->published()
            ->whereNull('outreach_opt_out_at')
            ->whereNotNull('organization_id')
            ->whereIn('id', OrganizationContact::query()->whereNotNull('clinic_id')->distinct()->select('clinic_id'))
            ->when($this->option('clinic'), function ($q, $ids): void {
                $q->whereIn('id', array_map('intval', (array) $ids));
            })
            ->when($this->option('city'), fn ($q) => $q->whereIn('city_id', $this->resolveCityIds()))
            ->when($this->option('region'), fn ($q) => $q->whereIn('city_id', $this->cityIdsForRegions()))
            ->orderBy('id');

        $processed = 0;
        $paused = false;

        foreach ($query->lazy(25) as $clinic) {
            if ($processed >= $limit) {
                break;
            }

            do {
                $result = $checker->check($clinic);
                if ($result['paused'] && $result['wait'] <= self::MAX_INLINE_WAIT) {
                    sleep(max(1, $result['wait']));
                }
            } while ($result['paused'] && $result['wait'] <= self::MAX_INLINE_WAIT);

            if ($result['paused']) {
                $this->warn("Проверка приостановлена: подождите {$result['wait']} с");
                $paused = true;

                break;
            }

            $this->line("Клиника {$clinic->id}: контакты проверены");
            $processed++;
        }

        $this->info("Клиник обработано: {$processed}".($paused ? '; остановлено по лимиту' : ''));

        return self::SUCCESS;
    }

    /** @return list<int> */
    private function resolveCityIds(): array
    {
        $ids = [];
        foreach ((array) $this->option('city') as $value) {
            $value = trim((string) $value);
            if ($value === '') {
                continue;
            }
            if (ctype_digit($value)) {
                $ids[] = (int) $value;

                continue;
            }
            $id = City::query()->where('slug', $value)->value('id');
            if ($id !== null) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /** @return list<int> */
    private function cityIdsForRegions(): array
    {
        $regionIds = [];
        foreach ((array) $this->option('region') as $value) {
            $value = trim((string) $value);
            if ($value === '') {
                continue;
            }
            if (ctype_digit($value)) {
                $regionIds[] = (int) $value;

                continue;
            }
            $id = Region::query()->where('slug', $value)->value('id');
            if ($id !== null) {
                $regionIds[] = (int) $id;
            }
        }

        if ($regionIds === []) {
            return [];
        }

        return City::query()->whereIn('region_id', $regionIds)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}
