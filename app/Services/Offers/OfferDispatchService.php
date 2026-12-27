<?php

namespace App\Services\Offers;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Clinic;
use App\Models\Offer;
use App\Models\OrganizationContact;
use App\Models\StopListEntry;
use App\Models\User;
use App\Rules\RussianPhone;
use App\Services\Audit;
use RuntimeException;

/**
 * Отправка одного КП из его карточки. Использует механику рассылок (стоп-лист, отписка, пиксель,
 * правило «не чаще раза в N дней»), но без массовой кампании: все отправки шаблона копятся
 * в служебной кампании со статусом «direct».
 */
class OfferDispatchService
{
    /** Каналы, отправляемые системой; остальные менеджер отправляет сам по готовому тексту. */
    public const AUTO = ['email', 'sms'];

    public const MANUAL = ['whatsapp', 'telegram', 'max', 'vk', 'phone'];

    public const MESSENGER = ['telegram', 'max', 'vk'];

    public function __construct(
        private readonly CampaignService $campaigns,
        private readonly OfferSettings $settings,
        private readonly SmsSender $sms,
        private readonly MessengerOfferSender $messenger,
        private readonly ContactValidator $contacts,
        private readonly OutreachRateGuard $rateGuard,
    ) {}

    /**
     * Каналы для этого КП: доступность, контакт и причина, если канал недоступен.
     *
     * @return list<array{key: string, label: string, mode: string, available: bool, reason: string|null, contact: string|null, link: string|null, last: array{status: string, at: string|null}|null, check: array{status: string, note: string|null}|null, rate: array{wait: int, used_today: int, daily: int}|null}>
     */
    public function channels(Offer $offer): array
    {
        $offer->loadMissing('clinic');
        if ($offer->clinic?->outreach_opt_out_at !== null) {
            return collect([...self::AUTO, ...self::MANUAL])->map(fn (string $channel) => [
                'key' => $channel,
                'label' => Campaign::CHANNELS[$channel] ?? $channel,
                'mode' => in_array($channel, self::AUTO, true) ? 'auto' : (in_array($channel, self::MESSENGER, true) ? 'messenger' : 'manual'),
                'available' => false,
                'reason' => 'Клиника отказалась от сообщений',
                'contact' => null,
                'link' => null,
                'last' => null,
                'check' => null,
                'rate' => null,
            ])->values()->all();
        }
        $last = $offer->recipients()->latest('id')->get()->unique('channel')->keyBy('channel');

        return collect([...self::AUTO, ...self::MANUAL])->map(function (string $channel) use ($offer, $last): array {
            // В отключённом для первых сообщений канале менеджер пишет сам, со своего телефона.
            $messenger = in_array($channel, self::MESSENGER, true)
                && ! in_array($channel, (array) config('outreach.paused_channels', []), true)
                && $this->messenger->available($channel);
            $contact = $messenger ? $this->messengerContact($offer->clinic, $channel) : $this->campaigns->contactFor($offer->clinic, $channel);
            $noContactReason = $messenger ? 'Нет контакта для отправки' : 'Нет подходящего контакта в карточке.';
            $reason = match (true) {
                $channel === 'email' && ! $this->emailConfigured() => 'Не настроена почта для КП (Интеграции → Почта для КП).',
                $channel === 'sms' && ! $this->sms->configured() => 'Не подключён SMS-шлюз (Интеграции → SMS).',
                in_array($channel, ['email', 'sms', 'whatsapp', 'phone'], true) && $contact === null => 'Нет подходящего контакта в карточке.',
                $messenger && $contact === null => $noContactReason,
                ! $messenger && in_array($channel, self::MESSENGER, true) && $contact === null => 'Нет подходящего контакта в карточке.',
                $contact !== null && StopListEntry::blocks($channel, $contact) => 'Контакт в стоп-листе.',
                default => null,
            };
            $check = $contact !== null && in_array($channel, ['telegram', 'max', 'vk', 'email'], true)
                ? $this->resolveCheck($offer->clinic, $channel, $contact)
                : null;
            // Контакт, не прошедший проверку, отправлять нельзя: кнопка становится неактивной, а менеджер может ввести свой.
            if ($reason === null && ($messenger || $channel === 'email') && in_array($check['status'] ?? null, ['service', 'bot', 'invalid', 'not_found'], true)) {
                $reason = 'Контакт не прошёл проверку: '.($check['note'] ?? $check['status']).'. Укажите другой.';
            }
            $recipient = $last->get($channel);
            $mode = in_array($channel, self::AUTO, true) ? 'auto' : ($messenger ? 'messenger' : 'manual');

            return [
                'key' => $channel,
                'label' => Campaign::CHANNELS[$channel] ?? $channel,
                'mode' => $mode,
                'available' => $reason === null,
                'reason' => $reason,
                'contact' => $contact,
                'link' => $mode === 'manual' && $reason === null ? $this->manualLink($offer, $channel, $contact) : null,
                'last' => $recipient ? ['status' => $recipient->status, 'at' => $recipient->sent_at?->format('d.m.Y H:i')] : null,
                'check' => $check,
                'rate' => $messenger ? $this->rateGuard->status()['send'][$channel] ?? null : null,
            ];
        })->values()->all();
    }

    /**
     * Отправить КП в канал. Автоканалы уходят сразу, ручные отмечаются как отправленные менеджером.
     */
    public function send(Offer $offer, string $channel, User $by, ?string $contact = null): CampaignRecipient
    {
        $offer->loadMissing('clinic');
        if ($offer->clinic?->outreach_opt_out_at !== null) {
            throw new RuntimeException('Клиника отказалась от сообщений.');
        }
        if (! $offer->isAvailable()) {
            throw new RuntimeException('КП отозвано или истекло — сформируйте новое.');
        }
        $info = collect($this->channels($offer))->firstWhere('key', $channel) ?? throw new RuntimeException('Неизвестный канал.');
        $typed = filled($contact);
        $contact = $typed ? $this->normalizeContact($channel, (string) $contact) : $info['contact'];
        $missingContactReasons = ['Нет подходящего контакта в карточке.', 'Нет контакта для отправки'];
        // Свой контакт менеджера заменяет отсутствующий или не прошедший проверку (он проверяется ниже заново).
        $replaceable = in_array($info['reason'], $missingContactReasons, true)
            || ($typed && str_starts_with((string) $info['reason'], 'Контакт не прошёл проверку'));
        if (! $info['available'] && ! ($contact && $replaceable)) {
            throw new RuntimeException((string) $info['reason']);
        }
        if ($info['mode'] !== 'messenger' && ($contact === null || $contact === '') && in_array($channel, ['telegram', 'max'], true)) {
            $contact = 'clinic:'.$offer->clinic_id;
        }
        if ($contact === null || $contact === '') {
            throw new RuntimeException('Нет контакта для отправки');
        }
        if (StopListEntry::blocks($channel, $contact)) {
            throw new RuntimeException('Контакт в стоп-листе.');
        }
        if (in_array($channel, ['telegram', 'max', 'vk', 'email'], true) && ! str_starts_with($contact, 'clinic:')) {
            // Мессенджеры через парсер и email проверяются строго (email — без DNS). Телефоны в мессенджерах
            // проверяет отдельная кнопка «Проверить номера» с лимитом, здесь удалённо — только ники и ссылки.
            // В ручном режиме отсекаем лишь служебные ссылки и ботов: формат менеджер выбирает сам.
            $strict = $info['mode'] === 'messenger' || $channel === 'email';
            $isPhone = preg_match('/^\+?\d{10,15}$/', (string) preg_replace('/[\s()-]+/', '', $contact)) === 1;
            $check = $this->contacts->checkValue($channel, $contact, remote: $info['mode'] === 'messenger' && ! $isPhone);
            $blocking = $strict ? ['service', 'bot', 'invalid', 'not_found'] : ['service', 'bot'];
            if (in_array($check['status'], $blocking, true)) {
                throw new RuntimeException($check['note'] ?? 'Контакт недоступен для отправки.');
            }
            if ($strict && filled($check['normalized'])) {
                $contact = $check['normalized'];
            }
        }
        $days = $this->settings->rules()['min_days_between'];
        $recent = CampaignRecipient::query()->where('channel', $channel)->where('contact', $contact)
            ->where('offer_id', '!=', $offer->id)->where('sent_at', '>', now()->subDays($days))->exists();
        if ($recent) {
            throw new RuntimeException("Этот контакт уже получал КП за последние {$days} дн.");
        }

        $recipient = CampaignRecipient::query()->updateOrCreate(
            ['campaign_id' => $this->directCampaign($offer, $by)->id, 'clinic_id' => $offer->clinic_id, 'channel' => $channel],
            ['offer_id' => $offer->id, 'contact' => $contact, 'status' => 'queued', 'error' => null, 'sent_by' => $by->id],
        );

        if (in_array($channel, self::AUTO, true)) {
            $this->campaigns->deliver($recipient);
            $recipient->refresh();
            if ($recipient->status !== 'sent') {
                throw new RuntimeException('Не удалось отправить: '.($recipient->error ?? 'ошибка провайдера'));
            }
        } elseif ($info['mode'] === 'messenger') {
            try {
                $this->messenger->send($recipient, $by);
                $recipient->advance('sent');
                if ($recipient->offer?->status === 'ready') {
                    $recipient->offer->update(['status' => 'sent']);
                }
                $recipient->refresh();
            } catch (RuntimeException $e) {
                $recipient->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000)]);
                throw $e;
            }
        } else {
            $this->campaigns->markManual($recipient, 'sent', $by);
        }
        Audit::log('offers.sent', $offer, ['channel' => $channel, 'by' => $by->id]);

        return $recipient;
    }

    private function messengerContact(Clinic $clinic, string $channel): ?string
    {
        $preferred = OrganizationContact::query()
            ->where('clinic_id', $clinic->id)
            ->where('type', $channel)
            ->where('check_status', 'ok')
            ->where('do_not_contact', false)
            ->orderByDesc('is_verified')
            ->orderBy('id')
            ->value('value');
        if (filled($preferred)) {
            return StopListEntry::normalize($channel, (string) $preferred);
        }

        return match ($channel) {
            'telegram' => $this->campaigns->contactFor($clinic, 'telegram') ?? $this->clinicMobile($clinic),
            'max' => $this->messenger->contactForMax($clinic),
            'vk' => $this->campaigns->contactFor($clinic, 'vk'),
            default => null,
        };
    }

    private function clinicMobile(Clinic $clinic): ?string
    {
        if (! filled($clinic->phone)) {
            return null;
        }
        $normalized = RussianPhone::normalize((string) $clinic->phone);

        return RussianPhone::isValid($normalized) && preg_match('/^\+79\d{9}$/', $normalized) === 1 ? $normalized : null;
    }

    /** Контакт, введённый менеджером: телефон приводится к +7XXXXXXXXXX, email проверяется. */
    private function normalizeContact(string $channel, string $value): string
    {
        if (in_array($channel, ['sms', 'phone', 'whatsapp', 'max'], true)) {
            if (! RussianPhone::isValid($value)) {
                throw new RuntimeException('Укажите российский номер в формате +7 (900) 000-00-00.');
            }

            return RussianPhone::normalize($value);
        }
        if ($channel === 'email' && filter_var(trim($value), FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('Некорректный email.');
        }

        return StopListEntry::normalize($channel, $value);
    }

    public function emailConfigured(): bool
    {
        return filled(config('mail.mailers.offers.host'));
    }

    /** Готовая ссылка для ручной отправки: мессенджер откроется с подставленным текстом. */
    private function manualLink(Offer $offer, string $channel, ?string $contact): ?string
    {
        $text = (string) ($offer->snapshot['messenger'] ?? $offer->snapshot['telegram'] ?? '');
        $digits = preg_replace('/\D+/', '', (string) $contact) ?? '';

        return match ($channel) {
            'whatsapp' => $digits !== '' ? 'https://wa.me/'.$digits.'?text='.rawurlencode($text) : null,
            'telegram' => 'https://t.me/share/url?url='.rawurlencode($offer->shortUrl()).'&text='.rawurlencode($text),
            'phone' => $digits !== '' ? 'tel:+'.$digits : null,
            default => null,
        };
    }

    /** @return array{status: string, note: string|null} */
    private function resolveCheck(Clinic $clinic, string $channel, string $contactValue): array
    {
        $types = CampaignService::CONTACT_TYPES[$channel] ?? [];
        $row = OrganizationContact::query()
            ->where('clinic_id', $clinic->id)
            ->whereIn('type', $types)
            ->where('value', $contactValue)
            ->first();
        if ($row !== null && filled($row->check_status)) {
            return ['status' => (string) $row->check_status, 'note' => $row->check_note];
        }

        $syntax = $this->contacts->syntax($channel, $contactValue);

        return ['status' => $syntax['status'], 'note' => $syntax['note']];
    }

    private function directCampaign(Offer $offer, User $by): Campaign
    {
        $offer->loadMissing('templateVersion');
        $templateId = (int) $offer->templateVersion?->offer_template_id;

        return Campaign::query()->firstOrCreate(
            ['offer_template_id' => $templateId, 'status' => 'direct'],
            ['name' => 'Отправки из карточек КП', 'channels' => [...self::AUTO, ...self::MANUAL], 'created_by' => $by->id, 'started_at' => now()],
        );
    }
}
