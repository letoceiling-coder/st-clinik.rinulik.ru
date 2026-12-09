<?php

namespace App\Console\Commands;

use App\Models\Clinic;
use App\Models\OrganizationContact;
use App\Rules\RussianPhone;
use App\Services\Offers\PhonePresenceChecker;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Фоновая проверка всех мобильных номеров клиник в одном мессенджере. Номера идут по порядку id
 * с запоминанием места; темп и дневной потолок задаёт outreach.rate_limits.phone_check.
 * Сообщений не отправляет.
 */
class SweepPhonePresence extends Command
{
    protected $signature = 'outreach:presence-sweep {channel : telegram, whatsapp или max} {--minutes=9 : сколько минут работать за запуск}';

    protected $description = 'Проверяет, у каких мобильных номеров клиник есть Telegram, WhatsApp или MAX';

    public function handle(PhonePresenceChecker $checker): int
    {
        $channel = (string) $this->argument('channel');
        $config = (array) config('outreach.presence_sweep');
        if (! in_array($channel, (array) ($config['channels'] ?? []), true)) {
            $this->error("Канал {$channel} не проверяется.");

            return self::INVALID;
        }
        if (! ($config['enabled'] ?? false) || ! $this->withinHours((array) ($config['hours'] ?? [9, 21]))) {
            return self::SUCCESS;
        }

        $this->ensureClinicPhonesInContacts();

        $deadline = now()->addMinutes(max(1, (int) $this->option('minutes')));
        $cursorKey = "outreach:presence-sweep:{$channel}:cursor";
        $checked = 0;

        while (now()->lt($deadline)) {
            $contact = $this->nextContact($checker, $channel, (int) Cache::get($cursorKey, 0));
            if ($contact === null) {
                Cache::forever("outreach:presence-sweep:{$channel}:finished_at", now()->toIso8601String());
                Cache::forever($cursorKey, 0);
                $this->info("{$channel}: все номера проверены");

                break;
            }

            $result = $checker->checkPhone($contact, $channel);
            if ($result['status'] === 'paused') {
                if (now()->addSeconds($result['wait'])->gte($deadline)) {
                    if ($result['note']) {
                        Log::info('presence sweep paused', ['channel' => $channel, 'wait' => $result['wait'], 'note' => $result['note']]);
                    }

                    break;
                }
                sleep(max(1, $result['wait']));

                continue;
            }

            Cache::forever($cursorKey, $contact->id);
            if ($result['status'] === 'error') {
                $checker->markError($contact, $channel, (string) $result['note']);
            }
            $checked += $result['status'] === 'ok' ? 1 : 0;
        }

        $this->line("{$channel}: проверено номеров за запуск — {$checked}");

        return self::SUCCESS;
    }

    private function nextContact(PhonePresenceChecker $checker, string $channel, int $afterId): ?OrganizationContact
    {
        $query = OrganizationContact::query()
            ->where('type', 'phone')
            ->where('do_not_contact', false)
            ->where('id', '>', $afterId)
            ->whereIn('clinic_id', Clinic::query()->published()->whereNull('outreach_opt_out_at')->select('id'))
            ->orderBy('id');

        foreach ($query->lazy(200) as $contact) {
            if ($checker->needsCheck($contact, $channel) && ! $this->hasRecentError($contact, $channel)) {
                return $contact;
            }
        }

        return null;
    }

    private function hasRecentError(OrganizationContact $contact, string $channel): bool
    {
        $row = ((array) ($contact->presence ?? []))[$channel] ?? null;

        return is_array($row) && isset($row['error']) && ! empty($row['checked_at'])
            && now()->subDay()->lt((string) $row['checked_at']);
    }

    /** Телефон из карточки клиники, которого нет в контактах, добавляется в контакты (раз в сутки). */
    private function ensureClinicPhonesInContacts(): void
    {
        if (! Cache::add('outreach:presence-sweep:clinic-phones', 1, now()->addDay())) {
            return;
        }
        Clinic::query()->whereNotNull('phone')->where('phone', '!=', '')->select(['id', 'phone'])->lazy(500)
            ->each(function (Clinic $clinic): void {
                $phone = RussianPhone::normalize((string) $clinic->phone);
                if (! RussianPhone::isValid($phone)) {
                    return;
                }
                $known = OrganizationContact::query()->where('clinic_id', $clinic->id)->where('type', 'phone')->pluck('value')
                    ->contains(fn ($value) => RussianPhone::normalize((string) $value) === $phone);
                if (! $known) {
                    OrganizationContact::query()->create(['clinic_id' => $clinic->id, 'type' => 'phone', 'value' => $phone, 'source' => 'clinic']);
                }
            });
    }

    /** @param  array{0?: int, 1?: int}  $hours */
    private function withinHours(array $hours): bool
    {
        $hour = (int) now('Europe/Moscow')->format('G');

        return $hour >= (int) ($hours[0] ?? 9) && $hour < (int) ($hours[1] ?? 21);
    }
}
