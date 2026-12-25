<?php

namespace App\Services\Offers;

use App\Exceptions\MessengerDeferredException;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Clinic;
use App\Models\Offer;
use App\Models\OutreachMessage;
use App\Models\User;
use App\Rules\RussianPhone;
use App\Services\Parser\ParserMessengerClient;
use App\Services\Parser\ParserMessengerException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class MessengerOfferSender
{
    private const OK_STATUSES = ['authorized', 'connected', 'online'];

    private const DISCONNECTED_CODES = ['NOT_CONNECTED', 'DISCONNECTED', 'LOGGED_OUT'];

    /** Через сколько секунд повторить, если аккаунт канала отключён. */
    private const RECONNECT_DELAY = 600;

    public function __construct(
        private readonly ParserMessengerClient $client,
        private readonly CampaignService $campaigns,
        private readonly OutreachRateGuard $rateGuard,
    ) {}

    public function available(string $channel): bool
    {
        return $this->channelMeta($channel) !== null;
    }

    public function profileId(string $channel): ?string
    {
        $meta = $this->channelMeta($channel);

        return $meta['profileId'] ?? null;
    }

    public function composeText(Offer $offer, ?string $override = null, ?string $channel = null): string
    {
        if ($override !== null && trim($override) !== '') {
            $text = trim($override);
        } else {
            $snapshot = (array) $offer->snapshot;
            $key = in_array($channel, ['telegram', 'max', 'vk', 'whatsapp'], true) ? $channel : 'messenger';
            $text = (string) ($snapshot[$key] ?? $snapshot['messenger'] ?? '');
            if ($key !== 'messenger' && $this->linkAfterReply($offer, $text)) {
                return trim($text);
            }
        }

        $short = $offer->shortUrl();
        if ($short !== '' && ! str_contains($text, $short)) {
            $text .= "\n\n".$short;
        }

        $stopUrl = route('offer.stop', ['code' => $offer->short_code]);

        return app(OfferRenderer::class)->withOptOutLine($text, $stopUrl);
    }

    /**
     * Первое сообщение без ссылок: если в тексте канала нет ссылки на КП, ссылку и строку отказа
     * не дописываем — их пришлёт ReplyVideoSender после ответа клиники.
     */
    private function linkAfterReply(Offer $offer, string $text): bool
    {
        if (! (bool) config('outreach.link_after_reply', true) || ! (bool) config('outreach.reply_video.enabled', true)) {
            return false;
        }

        return trim($text) !== '' && ! str_contains($text, 'http') && ! str_contains($text, $offer->shortUrl());
    }

    public function send(CampaignRecipient $recipient, ?User $by): void
    {
        $recipient->loadMissing('offer.clinic');
        $offer = $recipient->offer;
        if ($offer === null) {
            throw new RuntimeException('КП не найдено.');
        }

        $text = $this->composeText($offer, null, $recipient->channel);
        $pack = $this->presentationForOffer($offer, $recipient->channel, $text);
        $message = $this->sendRaw(
            $recipient->channel,
            (string) $recipient->contact,
            $text,
            'cr:'.$recipient->id,
            $by,
            [
                'campaign_recipient_id' => $recipient->id,
                'offer_id' => $offer->id,
                'clinic_id' => $offer->clinic_id,
                'presentation_skipped' => $pack['presentation_skipped'],
            ],
            $pack['media'],
        );

        $recipient->forceFill(['provider_id' => $message->sent_id ?? $recipient->provider_id])->save();
    }

    /**
     * @param  array{campaign_recipient_id?: int, offer_id?: int, clinic_id?: int, outreach_message_id?: int, account_id?: string|null, is_reply?: bool, presentation_skipped?: string|null, attach_presentation?: bool, offer?: Offer}  $context
     * @param  list<array{type: string, url: string, fileName: string}>  $media
     */
    public function sendRaw(string $channel, string $to, string $text, string $clientRef, ?User $by, array $context = [], array $media = []): OutreachMessage
    {
        $meta = $this->channelMeta($channel)
            ?? throw new MessengerDeferredException('Канал мессенджера недоступен.', self::RECONNECT_DELAY);

        $wait = $this->rateGuard->wait('send', $channel, (bool) ($context['is_reply'] ?? false));
        if ($wait > 0) {
            throw new MessengerDeferredException($this->limitMessage($channel, $wait), $wait);
        }

        if ($media === [] && isset($context['offer']) && $context['offer'] instanceof Offer) {
            $attach = (bool) ($context['attach_presentation'] ?? false);
            if ($attach) {
                $pack = $this->presentationForOffer($context['offer'], $channel, $text, true);
                $media = $pack['media'];
                $context['presentation_skipped'] = $pack['presentation_skipped'];
            }
        }

        try {
            $response = match ($channel) {
                'telegram' => $this->client->sendTelegram($to, $text, $clientRef, $media),
                'max' => $this->client->sendMax((string) $meta['profileId'], $to, $text, $clientRef, $media),
                'vk' => $this->client->sendVkProfile((string) $meta['profileId'], $to, $text, $clientRef, $media),
                'whatsapp' => $this->client->sendWhatsapp((string) $meta['profileId'], $to, $text, $clientRef, $media),
                default => throw new RuntimeException('Неизвестный канал.'),
            };
        } catch (ParserMessengerException $e) {
            throw $this->classifyParserError($channel, $e);
        } catch (ConnectionException $e) {
            throw new RuntimeException('Парсер недоступен, попробуйте позже.', 0, $e);
        }

        $this->rateGuard->hit('send', $channel);

        $chatId = (string) ($response['chat']['id'] ?? $response['peerId'] ?? $response['chatId'] ?? $response['jid'] ?? '');
        $messageId = (string) ($response['messageIds'][0] ?? $response['messageId'] ?? '');
        $sentId = (string) ($response['sentId'] ?? '');
        if ($channel === 'whatsapp' && $sentId === '' && $messageId !== '') {
            $sentId = $messageId;
        }
        $trackUntil = isset($response['trackRepliesUntil']) ? now()->parse((string) $response['trackRepliesUntil']) : now()->addHours(168);

        $payload = $response;
        if (filled($context['presentation_skipped'] ?? null)) {
            $payload = is_array($payload)
                ? [...$payload, 'presentation_skipped' => $context['presentation_skipped']]
                : ['presentation_skipped' => $context['presentation_skipped']];
        }

        $attributes = [
            'campaign_recipient_id' => $context['campaign_recipient_id'] ?? null,
            'offer_id' => $context['offer_id'] ?? null,
            'clinic_id' => $context['clinic_id'] ?? null,
            'channel' => $channel,
            'account_id' => $context['account_id'] ?? $meta['profileId'],
            'direction' => 'out',
            'sent_id' => $sentId !== '' ? $sentId : null,
            'chat_id' => $chatId !== '' ? $chatId : null,
            'message_id' => $messageId !== '' ? $messageId : null,
            'recipient' => $to,
            'text' => $text,
            'status' => 'sent',
            'error' => null,
            'track_until' => $trackUntil,
            'sent_by' => $by?->id,
            'payload' => $payload,
            'is_test' => str_starts_with($clientRef, 'test:'),
        ];

        if (isset($context['outreach_message_id'])) {
            $message = OutreachMessage::query()->findOrFail($context['outreach_message_id']);
            $message->update($attributes);

            return $message->refresh();
        }

        return OutreachMessage::query()->create($attributes);
    }

    /** Лимит и отключённый аккаунт откладывают отправку, остальные ошибки относятся к получателю. */
    private function classifyParserError(string $channel, ParserMessengerException $e): RuntimeException
    {
        $retryAfter = (int) ($e->retryAfter ?? 0);
        // Суточный лимит аккаунта парсер может вернуть без retryAfter, только текстом «30 из 30 за сутки».
        if ($retryAfter <= 0 && ($e->apiCode === 'DAILY_LIMIT' || preg_match('/\d+\s+из\s+\d+\s+за\s+сутки/u', $e->getMessage()) === 1)) {
            $retryAfter = $this->rateGuard->secondsUntilNextMoscowDay();
        }
        if ($retryAfter > 0) {
            $this->rateGuard->blockFor('send', $channel, $retryAfter);

            return new MessengerDeferredException($e->getMessage(), $retryAfter, $e);
        }
        if (in_array($e->apiCode, self::DISCONNECTED_CODES, true)) {
            Cache::forget("parser:messenger:available:{$channel}");

            return new MessengerDeferredException($e->getMessage(), self::RECONNECT_DELAY, $e);
        }

        return new RuntimeException($e->getMessage(), 0, $e);
    }

    /** @return array{profileId: string|null}|null */
    private function channelMeta(string $channel): ?array
    {
        if (! $this->client->configured()) {
            return null;
        }

        $cached = Cache::remember("parser:messenger:available:{$channel}", 60, function () use ($channel): array {
            try {
                if ($channel === 'whatsapp') {
                    $profileId = $this->firstWhatsappProfileId($this->client->whatsappProfiles());

                    return ['available' => $profileId !== null, 'profileId' => $profileId];
                }

                $connections = $this->client->connections();
            } catch (\Throwable) {
                return ['available' => false, 'profileId' => null];
            }

            $profileId = match ($channel) {
                'max' => $this->firstProfileId($connections['max'] ?? []),
                'vk' => $this->firstProfileId(is_array($connections['vk'] ?? null) ? ($connections['vk']['profiles'] ?? []) : []),
                default => null,
            };
            $available = match ($channel) {
                'telegram' => $this->telegramAvailable($connections),
                'max', 'vk' => $profileId !== null,
                default => false,
            };

            return ['available' => $available, 'profileId' => $profileId];
        });

        return $cached['available'] ? ['profileId' => $cached['profileId']] : null;
    }

    /** @param  array<string, mixed>  $connections */
    private function telegramAvailable(array $connections): bool
    {
        $accounts = $connections['accounts'] ?? [];
        if (is_array($accounts)) {
            foreach ($accounts as $row) {
                if (($row['service'] ?? '') === 'telegram' && in_array((string) ($row['status'] ?? ''), self::OK_STATUSES, true)) {
                    return true;
                }
            }
        }
        $telegram = $connections['telegram'] ?? [];
        if (is_array($telegram)) {
            foreach ($telegram as $row) {
                if (in_array((string) ($row['status'] ?? ''), self::OK_STATUSES, true)) {
                    return true;
                }
            }
        }

        try {
            $status = $this->client->telegramStatus();

            return ($status['connected'] ?? false) === true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @param  list<array<string, mixed>>|mixed  $profiles */
    private function firstProfileId(mixed $profiles): ?string
    {
        if (! is_array($profiles)) {
            return null;
        }
        foreach ($profiles as $row) {
            if (! is_array($row)) {
                continue;
            }
            if (in_array((string) ($row['status'] ?? ''), self::OK_STATUSES, true) && filled($row['id'] ?? null)) {
                return (string) $row['id'];
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $payload */
    private function firstWhatsappProfileId(array $payload): ?string
    {
        $profiles = $payload['profiles'] ?? [];
        if (! is_array($profiles)) {
            return null;
        }
        foreach ($profiles as $row) {
            if (! is_array($row)) {
                continue;
            }
            if (($row['status'] ?? '') === 'authorized'
                && ($row['connected'] ?? false) === true
                && filled($row['id'] ?? null)) {
                return (string) $row['id'];
            }
        }

        return null;
    }

    public function contactForMax(Clinic $clinic): ?string
    {
        $contact = $this->campaigns->contactFor($clinic, 'max') ?? $this->campaigns->contactFor($clinic, 'sms');
        if ($contact !== null) {
            return $contact;
        }
        if (filled($clinic->phone)) {
            $normalized = RussianPhone::normalize((string) $clinic->phone);

            // В MAX есть только мобильные номера: городской номер не подставляем.
            return RussianPhone::isValid($normalized) && preg_match('/^\+79\d{9}$/', $normalized) === 1 ? $normalized : null;
        }

        return null;
    }

    /**
     * @return array{media: list<array{type: string, url: string, fileName: string}>, presentation_skipped: string|null}
     */
    public function presentationForOffer(Offer $offer, string $channel, string $text, ?bool $forceAttach = null): array
    {
        $offer->loadMissing('templateVersion.template', 'clinic');
        $template = $offer->templateVersion?->template;
        if (! filled($template?->presentation_path)) {
            return ['media' => [], 'presentation_skipped' => null];
        }
        $want = $forceAttach ?? (bool) $template->attach_presentation;
        if (! $want) {
            return ['media' => [], 'presentation_skipped' => null];
        }
        if ($channel === 'telegram' && mb_strlen($text) > (int) config('outreach.limits.telegram_caption', 1024)) {
            return ['media' => [], 'presentation_skipped' => 'caption_limit'];
        }
        if (! in_array($channel, ['telegram', 'max', 'vk'], true)) {
            return ['media' => [], 'presentation_skipped' => null];
        }

        $url = Storage::disk('public')->url((string) $template->presentation_path);
        $fileName = $this->presentationFileName((string) $offer->clinic->name);
        $type = $channel === 'max' ? 'file' : 'document';

        return [
            'media' => [['type' => $type, 'url' => $url, 'fileName' => $fileName]],
            'presentation_skipped' => null,
        ];
    }

    private function presentationFileName(string $orgName): string
    {
        $base = 'МирКлиник — '.Str::of($orgName)->replace(["\r", "\n"], ' ')->trim();
        $name = $base.'.pdf';
        if (mb_strlen($name) <= 100) {
            return $name;
        }

        return rtrim(mb_substr($base, 0, 100 - mb_strlen('МирКлиник — .pdf'))).'.pdf';
    }

    private function limitMessage(string $channel, int $wait): string
    {
        $config = config("outreach.rate_limits.send.{$channel}");
        $daily = is_array($config) ? (int) ($config['daily'] ?? 0) : 0;
        $used = $this->rateGuard->usedToday('send', $channel);
        $label = Campaign::CHANNELS[$channel] ?? $channel;
        if ($daily > 0 && $used >= $daily) {
            return "Дневной лимит {$label} исчерпан, продолжим завтра.";
        }

        return "Лимит {$label}: следующая отправка через {$wait} с";
    }
}
