<?php

namespace App\Services\Offers;

use App\Models\Clinic;
use App\Models\OrganizationContact;
use App\Models\OutreachSuppression;
use App\Models\StopListEntry;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

class ContactAvailability
{
    /** @var list<string> */
    private const PRESENCE_CHANNELS = ['telegram', 'whatsapp', 'max'];

    /** @var list<string> */
    private const TYPED_CHANNELS = ['telegram', 'max', 'vk', 'email'];

    /**
     * @return array{telegram: bool|null, whatsapp: bool|null, max: bool|null, vk: bool|null, email: bool|null, checked_at: string|null}
     */
    public function forClinic(Clinic $clinic): array
    {
        $contacts = OrganizationContact::query()->where('clinic_id', $clinic->id)->get();

        return $this->aggregate($contacts);
    }

    /**
     * @param  Collection<int, Clinic>  $clinics
     * @return array<int, array{telegram: bool|null, whatsapp: bool|null, max: bool|null, vk: bool|null, email: bool|null, checked_at: string|null}>
     */
    public function forClinics(Collection $clinics): array
    {
        if ($clinics->isEmpty()) {
            return [];
        }

        $contacts = OrganizationContact::query()
            ->whereIn('clinic_id', $clinics->pluck('id'))
            ->get()
            ->groupBy('clinic_id');

        $out = [];
        foreach ($clinics as $clinic) {
            $out[$clinic->id] = $this->aggregate($contacts->get($clinic->id, new Collection));
        }

        return $out;
    }

    /**
     * @param  Collection<int, OrganizationContact>  $contacts
     * @return array{telegram: bool|null, whatsapp: bool|null, max: bool|null, vk: bool|null, email: bool|null, checked_at: string|null}
     */
    private function aggregate(Collection $contacts): array
    {
        $state = [];
        foreach (['telegram', 'whatsapp', 'max', 'vk', 'email'] as $channel) {
            $state[$channel] = ['usable' => false, 'checked' => false];
        }
        $latestCheck = null;

        foreach ($contacts as $contact) {
            if ($this->isExcluded($contact)) {
                continue;
            }

            $type = (string) $contact->type;
            if ($type === 'phone') {
                $presence = (array) ($contact->presence ?? []);
                foreach (self::PRESENCE_CHANNELS as $channel) {
                    $row = $presence[$channel] ?? null;
                    if (! is_array($row) || empty($row['checked_at'])) {
                        continue;
                    }
                    $checkedAt = Carbon::parse((string) $row['checked_at']);
                    $latestCheck = $this->latest($latestCheck, $checkedAt);
                    $state[$channel]['checked'] = true;
                    if (($row['exists'] ?? false) === true && ! $this->valueBlocked('phone', (string) $contact->value)) {
                        $state[$channel]['usable'] = true;
                    }
                }

                continue;
            }

            if (! in_array($type, self::TYPED_CHANNELS, true)) {
                continue;
            }

            if ($contact->checked_at !== null) {
                $latestCheck = $this->latest($latestCheck, $contact->checked_at);
                $state[$type]['checked'] = true;
            }

            if ((string) $contact->check_status !== 'ok') {
                continue;
            }

            if (! $this->valueBlocked($type, (string) $contact->value)) {
                $state[$type]['usable'] = true;
            }
        }

        return [
            'telegram' => $this->channelValue($state['telegram']),
            'whatsapp' => $this->channelValue($state['whatsapp']),
            'max' => $this->channelValue($state['max']),
            'vk' => $this->channelValue($state['vk']),
            'email' => $this->channelValue($state['email']),
            'checked_at' => $latestCheck?->toIso8601String(),
        ];
    }

    /**
     * @param  array{usable: bool, checked: bool}  $channelState
     */
    private function channelValue(array $channelState): ?bool
    {
        if ($channelState['usable']) {
            return true;
        }

        return $channelState['checked'] ? false : null;
    }

    private function latest(?Carbon $current, Carbon $candidate): Carbon
    {
        if ($current === null || $candidate->greaterThan($current)) {
            return $candidate;
        }

        return $current;
    }

    private function isExcluded(OrganizationContact $contact): bool
    {
        if ($contact->do_not_contact) {
            return true;
        }

        $channel = in_array((string) $contact->type, self::TYPED_CHANNELS, true)
            ? (string) $contact->type
            : 'phone';

        return $this->valueBlocked($channel, (string) $contact->value);
    }

    private function valueBlocked(string $channel, string $value): bool
    {
        if (StopListEntry::blocks($channel, $value)) {
            return true;
        }

        $kind = match ($channel) {
            'email' => 'email',
            'telegram' => 'telegram',
            'vk' => 'vk',
            'max' => 'max',
            'phone', 'whatsapp' => 'phone',
            default => null,
        };

        return $kind !== null && OutreachSuppression::blocks($kind, $value);
    }
}
