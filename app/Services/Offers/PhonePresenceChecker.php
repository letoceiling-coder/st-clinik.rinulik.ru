<?php

namespace App\Services\Offers;

use App\Models\Clinic;
use App\Models\OrganizationContact;
use App\Rules\RussianPhone;
use App\Services\Parser\ParserMessengerClient;
use App\Services\Parser\ParserMessengerException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PhonePresenceChecker
{
    public function __construct(
        private readonly ParserMessengerClient $client,
        private readonly MessengerOfferSender $messenger,
        private readonly OutreachRateGuard $guard,
    ) {}

    /**
     * @param  list<string>  $channels
     * @return array{rows: list<array{phone: string, telegram: bool|null|string, whatsapp: bool|null|string, max: bool|null|string, note: string|null}>, pause: string|null, wait: int}
     */
    public function checkClinic(Clinic $clinic, array $channels = ['telegram', 'whatsapp', 'max']): array
    {
        $rows = [];
        $pause = null;
        $pauseSeconds = 0;
        $phones = $this->collectPhones($clinic);

        foreach ($phones as $entry) {
            $row = ['phone' => $entry['phone'], 'telegram' => null, 'whatsapp' => null, 'max' => null, 'note' => $entry['note']];
            if ($entry['note'] !== null) {
                $rows[] = $row;

                continue;
            }

            $contact = $entry['contact'];
            foreach ($channels as $channel) {
                if ($pause !== null) {
                    break 2;
                }
                $cached = $this->cachedChannel($contact, $channel);
                if ($cached !== null) {
                    $row[$channel] = $cached;

                    continue;
                }

                if (! $this->channelConnected($channel)) {
                    $row[$channel] = null;
                    $row['note'] = $this->notConnectedNote($channel);

                    continue;
                }

                $wait = $this->guard->wait('phone_check', $channel);
                if ($wait > 0) {
                    $pause = "Проверка приостановлена: подождите {$wait} с";
                    $pauseSeconds = $wait;

                    break 2;
                }

                if (! $this->client->configured()) {
                    $row[$channel] = 'error';
                    $row['note'] = 'Парсер не настроен';

                    continue;
                }

                try {
                    $exists = $this->remoteExists($channel, $entry['phone']);
                    $this->storePresence($contact, $channel, $exists);
                    $this->syncChannelContact($clinic, $contact, $channel, $entry['phone'], $exists);
                    $this->guard->hit('phone_check', $channel);
                    $row[$channel] = $exists;
                } catch (ParserMessengerException|ConnectionException|\Throwable) {
                    $row[$channel] = 'error';
                }
            }
            $rows[] = $row;
        }

        return ['rows' => $rows, 'pause' => $pause, 'wait' => $pauseSeconds];
    }

    /**
     * Проверка одного мобильного номера в одном канале для фонового прохода. Тот же номер у другой клиники
     * повторно не запрашивается: результат берётся из кэша на срок recheck_days.
     * При ограничении со стороны мессенджера канал ставится на паузу.
     *
     * @return array{status: 'ok'|'cached'|'paused'|'error', exists: bool|null, wait: int, note: string|null}
     */
    public function checkPhone(OrganizationContact $contact, string $channel): array
    {
        $phone = RussianPhone::normalize((string) $contact->value);
        if (! $this->isMobile($phone) || $contact->clinic_id === null) {
            return ['status' => 'error', 'exists' => null, 'wait' => 0, 'note' => 'не мобильный номер'];
        }
        $clinic = Clinic::query()->find($contact->clinic_id);
        if ($clinic === null) {
            return ['status' => 'error', 'exists' => null, 'wait' => 0, 'note' => 'клиника не найдена'];
        }

        $cacheKey = "outreach:presence:{$channel}:{$phone}";
        $known = Cache::get($cacheKey);
        if (is_bool($known)) {
            $this->storePresence($contact, $channel, $known);
            $this->syncChannelContact($clinic, $contact, $channel, $phone, $known);

            return ['status' => 'cached', 'exists' => $known, 'wait' => 0, 'note' => null];
        }

        if (! $this->channelConnected($channel) || ! $this->client->configured()) {
            return ['status' => 'paused', 'exists' => null, 'wait' => 600, 'note' => $this->notConnectedNote($channel)];
        }
        $wait = $this->guard->wait('phone_check', $channel);
        if ($wait > 0) {
            return ['status' => 'paused', 'exists' => null, 'wait' => $wait, 'note' => null];
        }

        try {
            $exists = $this->remoteExists($channel, $phone);
        } catch (ParserMessengerException $e) {
            $this->guard->hit('phone_check', $channel);
            if (in_array($e->apiCode, ['FLOOD_WAIT', 'RATE_LIMIT', 'DAILY_LIMIT', 'TOO_MANY_REQUESTS', 'NOT_CONNECTED'], true) || $e->retryAfter !== null) {
                $seconds = max(900, (int) ($e->retryAfter ?? 0) + 60);
                $this->guard->blockFor('phone_check', $channel, $seconds);

                return ['status' => 'paused', 'exists' => null, 'wait' => $seconds, 'note' => $e->getMessage()];
            }

            return ['status' => 'error', 'exists' => null, 'wait' => 0, 'note' => $e->getMessage()];
        } catch (\Throwable $e) {
            $this->guard->hit('phone_check', $channel);

            return ['status' => 'error', 'exists' => null, 'wait' => 0, 'note' => $e->getMessage()];
        }

        $this->guard->hit('phone_check', $channel);
        Cache::put($cacheKey, $exists, now()->addDays((int) config('outreach.recheck_days', 30)));
        $this->storePresence($contact, $channel, $exists);
        $this->syncChannelContact($clinic, $contact, $channel, $phone, $exists);

        return ['status' => 'ok', 'exists' => $exists, 'wait' => 0, 'note' => null];
    }

    /** Нужна ли номеру проверка в канале: мобильный и давно (или ни разу) не проверялся. */
    public function needsCheck(OrganizationContact $contact, string $channel): bool
    {
        return $contact->type === 'phone'
            && $this->isMobile((string) $contact->value)
            && $this->cachedChannel($contact, $channel) === null;
    }

    /**
     * @return array{exists: bool|null, note: string|null}
     */
    public function checkRecipient(string $phone, string $channel): array
    {
        if (! $this->isMobile($phone)) {
            return ['exists' => null, 'note' => 'городской номер — не проверяется'];
        }
        $normalized = RussianPhone::normalize($phone);
        $wait = $this->guard->wait('phone_check', $channel);
        if ($wait > 0) {
            return ['exists' => null, 'note' => "Проверка приостановлена: подождите {$wait} с"];
        }
        if (! $this->client->configured()) {
            return ['exists' => null, 'note' => 'Парсер не настроен'];
        }

        try {
            $exists = $this->remoteExists($channel, $normalized);
            $this->guard->hit('phone_check', $channel);

            return [
                'exists' => $exists,
                'note' => $exists ? 'найден в '.mb_strtoupper($channel) : 'не найден в '.mb_strtoupper($channel),
            ];
        } catch (ParserMessengerException|ConnectionException|\Throwable $e) {
            return ['exists' => null, 'note' => 'не удалось проверить: '.$e->getMessage()];
        }
    }

    /**
     * @return list<array{phone: string, contact: OrganizationContact, note: string|null}>
     */
    private function collectPhones(Clinic $clinic): array
    {
        $seen = [];
        $out = [];
        $contacts = OrganizationContact::query()
            ->where('clinic_id', $clinic->id)
            ->where('type', 'phone')
            ->orderBy('id')
            ->get();

        foreach ($contacts as $contact) {
            $value = trim((string) $contact->value);
            if ($value === '') {
                continue;
            }
            $normalized = RussianPhone::normalize($value);
            if (! RussianPhone::isValid($normalized)) {
                continue;
            }
            if (! $this->isMobile($normalized)) {
                if (! isset($seen[$value])) {
                    $seen[$value] = true;
                    $out[] = ['phone' => $normalized, 'contact' => $contact, 'note' => 'городской номер — не проверяется'];
                }

                continue;
            }
            if (isset($seen[$normalized])) {
                continue;
            }
            $seen[$normalized] = true;
            $out[] = ['phone' => $normalized, 'contact' => $contact, 'note' => null];
        }

        if (filled($clinic->phone)) {
            $normalized = RussianPhone::normalize((string) $clinic->phone);
            if (RussianPhone::isValid($normalized) && ! isset($seen[$normalized])) {
                $seen[$normalized] = true;
                $inContacts = $contacts->contains(fn (OrganizationContact $c) => RussianPhone::normalize((string) $c->value) === $normalized);
                $row = $inContacts
                    ? $contacts->first(fn (OrganizationContact $c) => RussianPhone::normalize((string) $c->value) === $normalized)
                    : OrganizationContact::query()->create([
                        'clinic_id' => $clinic->id,
                        'parsed_organization_id' => $contacts->first()?->parsed_organization_id,
                        'type' => 'phone',
                        'value' => $normalized,
                        'source' => 'clinic',
                    ]);
                if (! $this->isMobile($normalized)) {
                    $out[] = ['phone' => $normalized, 'contact' => $row, 'note' => 'городской номер — не проверяется'];
                } else {
                    $out[] = ['phone' => $normalized, 'contact' => $row, 'note' => null];
                }
            }
        }

        return $out;
    }

    private function isMobile(string $value): bool
    {
        $normalized = RussianPhone::normalize($value);

        return RussianPhone::isValid($normalized) && preg_match('/^\+79\d{9}$/', $normalized) === 1;
    }

    private function cachedChannel(OrganizationContact $contact, string $channel): ?bool
    {
        $presence = (array) ($contact->presence ?? []);
        $row = $presence[$channel] ?? null;
        if (! is_array($row) || empty($row['checked_at'])) {
            return null;
        }
        $checkedAt = Carbon::parse((string) $row['checked_at']);
        if ($checkedAt->lte(now()->subDays((int) config('outreach.recheck_days', 30)))) {
            return null;
        }

        return isset($row['exists']) ? (bool) $row['exists'] : null;
    }

    private function storePresence(OrganizationContact $contact, string $channel, bool $exists): void
    {
        $this->writePresence($contact, $channel, ['exists' => $exists, 'checked_at' => now()->toIso8601String()]);
    }

    /** Номер не удалось проверить: отмечаем, чтобы фоновый проход не застревал на нём. */
    public function markError(OrganizationContact $contact, string $channel, string $note): void
    {
        $this->writePresence($contact, $channel, ['exists' => null, 'error' => mb_substr($note, 0, 200), 'checked_at' => now()->toIso8601String()]);
    }

    /**
     * Каналы проверяются параллельно разными процессами: перечитываем строку под блокировкой и меняем только свой канал.
     *
     * @param  array<string, mixed>  $row
     */
    private function writePresence(OrganizationContact $contact, string $channel, array $row): void
    {
        DB::transaction(function () use ($contact, $channel, $row): void {
            $fresh = OrganizationContact::query()->lockForUpdate()->find($contact->id) ?? $contact;
            $presence = (array) ($fresh->presence ?? []);
            $presence[$channel] = $row;
            $fresh->forceFill(['presence' => $presence])->save();
            $contact->setRawAttributes($fresh->getAttributes(), true);
        });
    }

    private function syncChannelContact(Clinic $clinic, OrganizationContact $phoneRow, string $channel, string $phone, bool $exists): void
    {
        $existing = OrganizationContact::query()
            ->where('clinic_id', $clinic->id)
            ->where('type', $channel)
            ->where('value', $phone)
            ->where('source', 'phone_check')
            ->first();

        if ($exists) {
            OrganizationContact::query()->updateOrCreate(
                [
                    'clinic_id' => $clinic->id,
                    'type' => $channel,
                    'value' => $phone,
                    'source' => 'phone_check',
                ],
                [
                    'parsed_organization_id' => $phoneRow->parsed_organization_id,
                    'check_status' => 'ok',
                    'check_note' => 'найден по номеру',
                    'checked_at' => now(),
                    'do_not_contact' => false,
                ],
            );

            return;
        }

        if ($existing !== null) {
            $existing->forceFill([
                'check_status' => 'not_found',
                'check_note' => null,
                'checked_at' => now(),
            ])->save();
        }
    }

    private function remoteExists(string $channel, string $phone): bool
    {
        if ($channel === 'telegram') {
            $response = $this->client->telegramPhone($phone);

            return ($response['exists'] ?? false) === true;
        }
        if ($channel === 'max') {
            $profileId = $this->messenger->profileId('max') ?? throw new \RuntimeException('MAX не подключён.');
            $response = $this->client->maxPhone($profileId, $phone);

            return ($response['exists'] ?? false) === true;
        }
        if ($channel === 'whatsapp') {
            $profileId = $this->messenger->profileId('whatsapp') ?? throw new \RuntimeException('WhatsApp не подключён.');
            $response = $this->client->whatsappNumbers($profileId, [$phone]);
            $first = ($response['results'] ?? [])[0] ?? null;

            return is_array($first) && ($first['exists'] ?? false) === true;
        }

        throw new \InvalidArgumentException("Unsupported channel: {$channel}");
    }

    private function channelConnected(string $channel): bool
    {
        return match ($channel) {
            'telegram' => true,
            'max', 'whatsapp' => $this->messenger->profileId($channel) !== null,
            default => false,
        };
    }

    private function notConnectedNote(string $channel): string
    {
        return match ($channel) {
            'whatsapp' => 'WhatsApp не подключён',
            'max' => 'MAX не подключён',
            'telegram' => 'Telegram не подключён',
            default => mb_strtoupper($channel).' не подключён',
        };
    }
}
