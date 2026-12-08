<?php

namespace App\Services\Offers;

use App\Models\Clinic;
use App\Models\OrganizationContact;
use App\Models\StopListEntry;
use App\Rules\RussianPhone;
use Illuminate\Database\Eloquent\Collection;

/**
 * Шаги цепочки мессенджеров для одной клиники (email планируется отдельно в CampaignService).
 */
class OutreachChainPlanner
{
    public function __construct(
        private readonly CampaignService $campaigns,
        private readonly OfferSettings $settings,
    ) {}

    /**
     * @return list<array{channel: string, contact: string}>
     */
    public function steps(Clinic $clinic): array
    {
        $minDays = $this->settings->rules()['min_days_between'];
        $contacts = OrganizationContact::query()
            ->where('clinic_id', $clinic->id)
            ->where('do_not_contact', false)
            ->orderBy('id')
            ->get();

        $steps = [];
        $seen = [];

        foreach ((array) config('outreach.chain.priority', []) as $channel) {
            foreach ($this->contactsForChannel($clinic, $channel, $contacts) as $contact) {
                $normalized = StopListEntry::normalize($channel, $contact);
                $key = "{$channel}|{$normalized}";
                if (isset($seen[$key])) {
                    continue;
                }
                if (StopListEntry::blocks($channel, $normalized)) {
                    continue;
                }
                if ($this->campaigns->recentlyContacted($channel, $normalized, $minDays)) {
                    continue;
                }
                $seen[$key] = true;
                $steps[] = ['channel' => $channel, 'contact' => $normalized];
            }
        }

        return $steps;
    }

    /**
     * @param  Collection<int, OrganizationContact>  $contacts
     * @return list<string>
     */
    private function contactsForChannel(Clinic $clinic, string $channel, $contacts): array
    {
        $out = [];

        if ($channel === 'telegram') {
            foreach ($contacts->where('type', 'phone') as $row) {
                $presence = (array) ($row->presence ?? []);
                $tg = $presence['telegram'] ?? null;
                if (! is_array($tg) || ($tg['exists'] ?? false) !== true) {
                    continue;
                }
                $phone = RussianPhone::normalize((string) $row->value);
                if ($phone !== '') {
                    $out[] = $phone;
                }
            }
            foreach ($contacts->where('type', 'telegram') as $row) {
                if ((string) $row->check_status === 'ok' && filled($row->value)) {
                    $out[] = StopListEntry::normalize('telegram', (string) $row->value);
                }
            }

            return $out;
        }

        if ($channel === 'whatsapp') {
            foreach ($contacts->where('type', 'phone') as $row) {
                $presence = (array) ($row->presence ?? []);
                $wa = $presence['whatsapp'] ?? null;
                if (! is_array($wa) || ($wa['exists'] ?? false) !== true) {
                    continue;
                }
                $phone = RussianPhone::normalize((string) $row->value);
                if ($phone !== '') {
                    $out[] = $phone;
                }
            }

            return $out;
        }

        if ($channel === 'max') {
            foreach ($contacts->where('type', 'phone') as $row) {
                $presence = (array) ($row->presence ?? []);
                $max = $presence['max'] ?? null;
                if (! is_array($max) || ($max['exists'] ?? false) !== true) {
                    continue;
                }
                $phone = RussianPhone::normalize((string) $row->value);
                if ($phone !== '') {
                    $out[] = $phone;
                }
            }
            foreach ($contacts->where('type', 'max') as $row) {
                if ((string) $row->check_status === 'ok' && filled($row->value)) {
                    $out[] = StopListEntry::normalize('max', (string) $row->value);
                }
            }

            return $out;
        }

        if ($channel === 'vk') {
            foreach ($contacts->where('type', 'vk') as $row) {
                if ((string) $row->check_status === 'ok' && filled($row->value)) {
                    $out[] = StopListEntry::normalize('vk', (string) $row->value);
                }
            }
        }

        return $out;
    }
}
