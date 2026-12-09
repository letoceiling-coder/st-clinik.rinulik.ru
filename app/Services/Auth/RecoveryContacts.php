<?php

namespace App\Services\Auth;

use App\Models\CampaignRecipient;
use App\Models\Clinic;
use App\Models\Organization;
use App\Models\User;
use App\Services\Offers\OutreachGate;
use Illuminate\Support\Collection;

/**
 * Подтверждённые контакты для восстановления пароля: настоящий e-mail аккаунта и мессенджеры,
 * из которых подключённая клиника владельца отвечала на наше предложение (это доказано перепиской).
 * Открытые контакты клиники без переписки сюда не попадают: это часто общий номер регистратуры.
 */
class RecoveryContacts
{
    /** Порядок отправки по номеру телефона. */
    public const PHONE_CHANNELS = ['telegram', 'whatsapp', 'max'];

    public const MESSENGERS = ['telegram', 'whatsapp', 'max', 'vk'];

    public const LABELS = ['email' => 'E-mail', 'telegram' => 'Telegram', 'whatsapp' => 'WhatsApp', 'max' => 'MAX', 'vk' => 'ВКонтакте'];

    public function __construct(private readonly OutreachGate $gate) {}

    /**
     * @return list<array{key: string, channel: string, to: string, label: string}>
     */
    public function forUser(User $user): array
    {
        $contacts = [];
        if (! $user->usesPlaceholderEmail() && filled($user->email)) {
            $contacts[] = ['key' => 'email', 'channel' => 'email', 'to' => (string) $user->email, 'label' => 'E-mail '.self::mask('email', (string) $user->email)];
        }

        $clinicIds = Clinic::query()
            ->whereIn('organization_id', Organization::query()->where('owner_id', $user->id)->select('id'))
            ->pluck('id');
        if ($clinicIds->isEmpty()) {
            return $contacts;
        }

        $seen = [];
        CampaignRecipient::query()
            ->whereIn('clinic_id', $clinicIds)
            ->whereNotNull('chat_replied_at')
            ->whereIn('channel', self::MESSENGERS)
            ->orderBy('id')
            ->get(['channel', 'contact'])
            ->sortBy(fn (CampaignRecipient $r) => array_search($r->channel, self::MESSENGERS, true))
            ->each(function (CampaignRecipient $recipient) use (&$contacts, &$seen): void {
                $to = $this->gate->normalize((string) $recipient->channel, (string) $recipient->contact);
                if ($recipient->channel !== 'vk' && preg_match('/^7\d{10}$/', $to)) {
                    $to = '+'.$to;
                }
                $key = $recipient->channel.':'.$to;
                if ($to === '' || isset($seen[$key])) {
                    return;
                }
                $seen[$key] = true;
                $contacts[] = [
                    'key' => $key,
                    'channel' => (string) $recipient->channel,
                    'to' => $to,
                    'label' => self::LABELS[$recipient->channel].' '.self::mask((string) $recipient->channel, $to),
                ];
            });

        return $contacts;
    }

    public function find(User $user, string $key): ?array
    {
        return collect($this->forUser($user))->firstWhere('key', $key);
    }

    /**
     * Владельцы клиник, у которых этот номер подтверждён перепиской, и первый подходящий канал для каждого.
     *
     * @return Collection<int, array{user: User, contact: array{key: string, channel: string, to: string, label: string}}>
     */
    public function ownersByPhone(string $phone): Collection
    {
        $normalized = $this->gate->normalize('telegram', $phone);
        if (! preg_match('/^\+?7\d{10}$/', $normalized)) {
            return collect();
        }
        $tail = substr(preg_replace('/\D+/', '', $normalized) ?? '', -10);

        return CampaignRecipient::query()
            ->whereNotNull('chat_replied_at')
            ->whereIn('channel', self::PHONE_CHANNELS)
            ->where('contact', 'like', '%'.substr($tail, -4))
            ->with('clinic.organization.owner')
            ->get()
            ->filter(fn (CampaignRecipient $r) => $this->gate->normalize((string) $r->channel, (string) $r->contact) === $normalized)
            ->map(fn (CampaignRecipient $r) => $r->clinic?->organization?->owner)
            ->filter(fn (?User $owner) => $owner !== null && $owner->isActive())
            ->unique('id')
            ->map(function (User $owner) use ($normalized) {
                $contact = collect($this->forUser($owner))
                    ->filter(fn (array $c) => in_array($c['channel'], self::PHONE_CHANNELS, true) && $this->gate->normalize($c['channel'], $c['to']) === $normalized)
                    ->sortBy(fn (array $c) => array_search($c['channel'], self::PHONE_CHANNELS, true))
                    ->first();

                return $contact ? ['user' => $owner, 'contact' => $contact] : null;
            })
            ->filter()
            ->values();
    }

    public static function mask(string $channel, string $value): string
    {
        if ($channel === 'email') {
            [$name, $domain] = array_pad(explode('@', $value, 2), 2, '');

            return mb_substr($name, 0, 2).'•••@'.$domain;
        }
        $digits = preg_replace('/\D+/', '', $value) ?? '';
        if ($channel !== 'vk' && strlen($digits) >= 10) {
            return '+7 ••• •••-••-'.substr($digits, -2);
        }

        return mb_substr($value, 0, 3).'•••'.mb_substr($value, -2);
    }
}
