<?php

namespace App\Console\Commands;

use App\Models\City;
use App\Models\Clinic;
use App\Models\OrganizationContact;
use App\Models\Region;
use App\Services\Offers\ContactValidator;
use App\Services\Offers\PhonePresenceChecker;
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

    public function handle(PhonePresenceChecker $presence, ContactValidator $validator): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $channels = $this->parseChannels((string) $this->option('channels'));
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
        $phonesChecked = 0;
        $typedChecked = 0;
        $paused = false;

        foreach ($query->lazy(25) as $clinic) {
            if ($processed >= $limit) {
                break;
            }

            if (! $this->clinicHasReachableContacts($clinic)) {
                continue;
            }

            $phoneResult = $presence->checkClinic($clinic, $channels);
            while ($phoneResult['pause'] !== null && $phoneResult['wait'] <= self::MAX_INLINE_WAIT) {
                sleep(max(1, $phoneResult['wait']));
                $phoneResult = $presence->checkClinic($clinic, $channels);
            }
            $phonesChecked += count($phoneResult['rows']);
            foreach ($phoneResult['rows'] as $row) {
                $this->line("{$clinic->id}: {$row['phone']} tg=".json_encode($row['telegram']).' wa='.json_encode($row['whatsapp']).' max='.json_encode($row['max']));
            }

            if ($phoneResult['pause'] !== null) {
                $this->warn($phoneResult['pause']);
                $paused = true;

                break;
            }

            $typed = OrganizationContact::query()
                ->where('clinic_id', $clinic->id)
                ->where('do_not_contact', false)
                ->whereIn('type', ['telegram', 'max', 'vk', 'email'])
                ->orderBy('id')
                ->get();

            foreach ($typed as $contact) {
                $validator->check($contact, true);
                $typedChecked++;
            }

            $processed++;
        }

        $this->info("Клиник обработано: {$processed}; номеров: {$phonesChecked}; контактов: {$typedChecked}".($paused ? '; остановлено по лимиту' : ''));

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function parseChannels(string $raw): array
    {
        $parts = array_values(array_filter(array_map('trim', explode(',', $raw))));

        return $parts === [] ? ['telegram', 'whatsapp', 'max'] : $parts;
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

    private function clinicHasReachableContacts(Clinic $clinic): bool
    {
        return OrganizationContact::query()
            ->where('clinic_id', $clinic->id)
            ->where('do_not_contact', false)
            ->exists();
    }
}
