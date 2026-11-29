<?php

namespace App\Services\Offers;

use App\Models\CampaignRecipient;
use App\Models\Clinic;
use App\Models\OutreachMessage;
use App\Models\User;
use App\Rules\RussianPhone;
use App\Services\Parser\ParserMessengerClient;
use App\Services\Parser\ParserMessengerException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class MessengerOfferSender
{
    private const OK_STATUSES = ['authorized', 'connected', 'online'];

    public function __construct(
        private readonly ParserMessengerClient $client,
        private readonly CampaignService $campaigns,
    ) {}

    public function available(string $channel): bool
    {
        return $this->channelMeta($channel) !== null;
    }

    /** @return array{profileId: string|null}|null */
    private function channelMeta(string $channel): ?array
    {
        if (! $this->client->configured()) {
            return null;
        }

        // Недоступность тоже кэшируется (available=false), иначе каждая карточка КП ждёт парсер заново.
        $cached = Cache::remember("parser:messenger:available:{$channel}", 60, function () use ($channel): array {
            try {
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

    public function send(CampaignRecipient $recipient, ?User $by): void
    {
        $recipient->loadMissing('offer.clinic');
        $offer = $recipient->offer;
        if ($offer === null) {
            throw new RuntimeException('КП не найдено.');
        }
        $meta = $this->channelMeta($recipient->channel) ?? throw new RuntimeException('Канал мессенджера недоступен.');

        $text = (string) ($offer->snapshot['messenger'] ?? '');
        $short = $offer->shortUrl();
        if ($short !== '' && ! str_contains($text, $short)) {
            $text .= "\n\n".$short;
        }
        $text .= "\n\nЕсли не хотите получать такие сообщения, ответьте «СТОП».";
        $clientRef = 'cr:'.$recipient->id;
        $to = $recipient->contact;

        try {
            $response = match ($recipient->channel) {
                'telegram' => $this->client->sendTelegram($to, $text, $clientRef),
                'max' => $this->client->sendMax((string) $meta['profileId'], $to, $text, $clientRef),
                'vk' => $this->client->sendVkProfile((string) $meta['profileId'], $to, $text, $clientRef),
                default => throw new RuntimeException('Неизвестный канал.'),
            };
        } catch (ParserMessengerException $e) {
            throw new RuntimeException($e->getMessage(), 0, $e);
        } catch (ConnectionException $e) {
            throw new RuntimeException('Парсер недоступен, попробуйте позже.', 0, $e);
        }

        $chatId = (string) ($response['chat']['id'] ?? $response['peerId'] ?? $response['chatId'] ?? '');
        $messageId = (string) ($response['messageIds'][0] ?? $response['messageId'] ?? '');
        $sentId = (string) ($response['sentId'] ?? '');
        $trackUntil = isset($response['trackRepliesUntil']) ? now()->parse((string) $response['trackRepliesUntil']) : now()->addHours(168);

        OutreachMessage::query()->create([
            'campaign_recipient_id' => $recipient->id,
            'offer_id' => $offer->id,
            'clinic_id' => $offer->clinic_id,
            'channel' => $recipient->channel,
            'account_id' => $meta['profileId'],
            'direction' => 'out',
            'sent_id' => $sentId !== '' ? $sentId : null,
            'chat_id' => $chatId !== '' ? $chatId : null,
            'message_id' => $messageId !== '' ? $messageId : null,
            'recipient' => $to,
            'text' => $text,
            'status' => 'sent',
            'track_until' => $trackUntil,
            'sent_by' => $by?->id,
            'payload' => $response,
        ]);

        $recipient->forceFill(['provider_id' => $sentId !== '' ? $sentId : $recipient->provider_id])->save();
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

    public function contactForMax(Clinic $clinic): ?string
    {
        $contact = $this->campaigns->contactFor($clinic, 'max') ?? $this->campaigns->contactFor($clinic, 'sms');
        if ($contact !== null) {
            return $contact;
        }
        if (filled($clinic->phone)) {
            $normalized = RussianPhone::normalize((string) $clinic->phone);

            return RussianPhone::isValid($normalized) ? $normalized : null;
        }

        return null;
    }
}
