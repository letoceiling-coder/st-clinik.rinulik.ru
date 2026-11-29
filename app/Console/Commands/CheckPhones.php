<?php

namespace App\Console\Commands;

use App\Models\Clinic;
use App\Models\OrganizationContact;
use App\Rules\RussianPhone;
use App\Services\Offers\OutreachRateGuard;
use App\Services\Offers\PhonePresenceChecker;
use Illuminate\Console\Command;

class CheckPhones extends Command
{
    protected $signature = 'outreach:check-phones {--limit=50} {--city=}';

    protected $description = 'Проверяет мобильные номера клиник в MAX и Telegram';

    public function handle(PhonePresenceChecker $checker, OutreachRateGuard $guard): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $cityId = $this->option('city');
        $clinicIds = OrganizationContact::query()
            ->where('type', 'phone')
            ->whereNotNull('clinic_id')
            ->distinct()
            ->pluck('clinic_id');

        $query = Clinic::query()
            ->whereIn('id', $clinicIds)
            ->orWhere(function ($q): void {
                $q->whereNotNull('phone')->where('phone', '!=', '');
            })
            ->when(filled($cityId), fn ($q) => $q->where('city_id', (int) $cityId))
            ->orderBy('id');

        $done = 0;
        foreach ($query->lazy(50) as $clinic) {
            if ($done >= $limit) {
                break;
            }
            if (! $this->hasUncheckedMobile($clinic)) {
                continue;
            }
            if ($guard->wait('phone_check', 'telegram') > 0 || $guard->wait('phone_check', 'max') > 0) {
                $this->warn('Лимит проверки — остановка.');

                break;
            }

            $result = $checker->checkClinic($clinic);
            foreach ($result['rows'] as $row) {
                $this->line("{$clinic->id}: {$row['phone']} tg=".json_encode($row['telegram']).' max='.json_encode($row['max']));
            }
            if ($result['pause'] !== null) {
                $this->warn($result['pause']);

                break;
            }

            $interval = max(
                (int) config('outreach.rate_limits.phone_check.telegram.min_interval', 10),
                (int) config('outreach.rate_limits.phone_check.max.min_interval', 5),
            );
            if ($interval > 0) {
                sleep(min(30, $interval));
            }
            $done++;
        }

        $this->info("Проверено клиник: {$done}");

        return self::SUCCESS;
    }

    private function hasUncheckedMobile(Clinic $clinic): bool
    {
        $phones = OrganizationContact::query()->where('clinic_id', $clinic->id)->where('type', 'phone')->pluck('value');
        if (filled($clinic->phone)) {
            $phones->push((string) $clinic->phone);
        }
        foreach ($phones as $raw) {
            $n = RussianPhone::normalize((string) $raw);
            if (preg_match('/^\+79\d{9}$/', $n) !== 1) {
                continue;
            }
            $contact = OrganizationContact::query()
                ->where('clinic_id', $clinic->id)
                ->where('type', 'phone')
                ->where('value', $n)
                ->first();
            if ($contact === null) {
                return true;
            }
            $presence = (array) ($contact->presence ?? []);
            foreach (['telegram', 'max'] as $channel) {
                $row = $presence[$channel] ?? null;
                if (! is_array($row) || empty($row['checked_at'])) {
                    return true;
                }
            }
        }

        return false;
    }
}
