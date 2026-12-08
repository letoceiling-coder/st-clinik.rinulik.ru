<?php

namespace App\Services\Parser;

use App\Services\Offers\OutreachGate;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class ParserMessengerClient
{
    private const TRACK_HOURS = 168;

    /** @var list<string> */
    public const WEBHOOK_EVENTS = [
        'message.reply',
        'message.received',
        'message.read',
        'message.edited',
        'account.status',
        'vk.message.reply',
        'vk.message.received',
        'vk.message.read',
        'vk.message.edited',
        'vk.messages.permission',
        'vk.community.status',
        'vk.profile.message.reply',
        'vk.profile.message.received',
        'vk.profile.message.read',
        'vk.profile.message.edited',
        'vk.profile.status',
        'max.message.reply',
        'max.message.received',
        'max.message.read',
        'max.profile.status',
        'max.channel.post',
        'max.message.group',
        'whatsapp.message.reply',
        'whatsapp.message.received',
        'whatsapp.message.delivered',
        'whatsapp.message.read',
        'whatsapp.profile.status',
    ];

    public function __construct(
        private readonly string $baseUrl,
        private readonly ?string $apiKey,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            rtrim((string) config('services.parser_ai.base_url'), '/'),
            config('services.parser_ai.api_key') ?: null,
        );
    }

    public function configured(): bool
    {
        return $this->baseUrl !== '' && filled($this->apiKey);
    }

    /** @return array<string, mixed> */
    public function connections(): array
    {
        return $this->request('GET', '/api/v1/connections');
    }

    /** @return array<string, mixed> */
    public function telegramStatus(): array
    {
        return $this->request('GET', '/api/v1/telegram/status');
    }

    /** @return array<string, mixed> */
    public function maxProfiles(): array
    {
        return $this->request('GET', '/api/v1/max/profiles');
    }

    /** @return array<string, mixed> */
    public function whatsappProfiles(): array
    {
        return $this->request('GET', '/api/v1/whatsapp/profiles');
    }

    /**
     * @param  list<string>  $phones
     * @return array<string, mixed>
     */
    public function whatsappNumbers(string $profileId, array $phones): array
    {
        return $this->request('GET', "/api/v1/whatsapp/profiles/{$profileId}/numbers", null, [
            'phones' => implode(',', $phones),
        ]);
    }

    /** @return array<string, mixed> */
    public function vkProfiles(): array
    {
        return $this->request('GET', '/api/v1/vk/profiles');
    }

    /** @return array<string, mixed> */
    public function createConnectLink(string $label, int $ttlHours): array
    {
        return $this->request('POST', '/api/v1/connect-links', ['label' => $label, 'ttlHours' => $ttlHours]);
    }

    /** @return array<string, mixed> */
    public function webhook(): array
    {
        return $this->request('GET', '/api/v1/webhook');
    }

    /**
     * @return array<string, mixed>
     */
    public function putWebhook(string $url, bool $rotateSecret = false, ?bool $enabled = null, ?array $events = null): array
    {
        $body = array_filter([
            'url' => $url,
            'rotateSecret' => $rotateSecret ? true : null,
            'enabled' => $enabled,
            'events' => $events,
        ], fn ($v) => $v !== null);

        return $this->request('PUT', '/api/v1/webhook', $body);
    }

    /** @return array<string, mixed> */
    public function testWebhook(): array
    {
        return $this->request('POST', '/api/v1/webhook/test');
    }

    /** @return array<string, mixed> */
    public function telegramResolve(string $to): array
    {
        return $this->request('GET', '/api/v1/telegram/resolve', null, ['to' => $to]);
    }

    /** @return array<string, mixed> */
    public function telegramPhone(string $phone): array
    {
        return $this->request('GET', '/api/v1/telegram/phone', null, ['phone' => $phone]);
    }

    /** @return array<string, mixed> */
    public function vkResolve(string $peer): array
    {
        return $this->request('GET', '/api/v1/vk/resolve', null, ['peer' => $peer]);
    }

    /**
     * Открытые поля людей ВКонтакте от имени личного профиля (сообщества не возвращает).
     *
     * @return array<string, mixed>
     */
    public function vkPeople(string $profileId, string $ids): array
    {
        return $this->request('GET', "/api/v1/vk/profiles/{$profileId}/people", null, ['ids' => $ids]);
    }

    /**
     * Метод чтения VK API от имени личного профиля, например groups.getById.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function vkCall(string $profileId, string $method, array $params): array
    {
        return $this->request('POST', "/api/v1/vk/profiles/{$profileId}/call", ['method' => $method, 'params' => $params]);
    }

    /** @return array<string, mixed> */
    public function maxPhone(string $profileId, string $phone): array
    {
        return $this->request('GET', "/api/v1/max/profiles/{$profileId}/people/phone", null, ['phone' => $phone]);
    }

    /**
     * @param  list<array{type: string, url: string, fileName: string}>  $media
     * @return array<string, mixed>
     */
    public function sendTelegram(string $to, string $text, string $clientRef, array $media = []): array
    {
        $this->gate()->assertCanSend('telegram', $to, str_starts_with($clientRef, 'test:'));
        $body = [
            'to' => $to,
            'text' => $text,
            'trackReplies' => true,
            'trackHours' => self::TRACK_HOURS,
            'clientRef' => $clientRef,
        ];
        if ($media !== []) {
            $body['media'] = $media;
        }

        return $this->request('POST', '/api/v1/telegram/messages', $body);
    }

    /**
     * @param  list<array{type: string, url: string, fileName: string}>  $media
     * @return array<string, mixed>
     */
    public function sendMax(string $profileId, string $to, string $text, string $clientRef, array $media = []): array
    {
        $this->gate()->assertCanSend('max', $to, str_starts_with($clientRef, 'test:'));
        $body = [
            'to' => $to,
            'text' => $text,
            'trackReplies' => true,
            'trackHours' => self::TRACK_HOURS,
            'clientRef' => $clientRef,
        ];
        if ($media !== []) {
            $body['media'] = $media;
        }

        return $this->request('POST', "/api/v1/max/profiles/{$profileId}/messages", $body);
    }

    /**
     * @param  list<array{type: string, url: string, fileName: string}>  $media
     * @return array<string, mixed>
     */
    public function sendVkProfile(string $profileId, string $to, string $text, string $clientRef, array $media = []): array
    {
        $this->gate()->assertCanSend('vk', $to, str_starts_with($clientRef, 'test:'));
        $body = [
            'to' => $to,
            'text' => $text,
            'trackReplies' => true,
            'trackHours' => self::TRACK_HOURS,
            'clientRef' => $clientRef,
        ];
        if ($media !== []) {
            $body['media'] = $media;
        }

        return $this->request('POST', "/api/v1/vk/profiles/{$profileId}/messages", $body);
    }

    /**
     * @param  list<array{type: string, url: string, fileName: string}>  $media
     * @return array<string, mixed>
     */
    public function sendWhatsapp(string $profileId, string $to, string $text, string $clientRef, array $media = []): array
    {
        $this->gate()->assertCanSend('whatsapp', $to, str_starts_with($clientRef, 'test:'));
        $body = [
            'to' => $to,
            'text' => $text,
            'trackReplies' => true,
            'clientRef' => $clientRef,
        ];
        if ($media !== []) {
            $body['media'] = $media;
        }

        return $this->request('POST', "/api/v1/whatsapp/profiles/{$profileId}/messages", $body);
    }

    /**
     * @return array<string, mixed>
     */
    public function events(string $feed, ?int $after = null, int $limit = 100, bool $latest = false): array
    {
        $path = match ($feed) {
            'telegram' => '/api/v1/telegram/events',
            'vk' => '/api/v1/vk/profile-events',
            'max' => '/api/v1/max/profile-events',
            'whatsapp' => '/api/v1/whatsapp/profile-events',
            default => throw new \InvalidArgumentException("Unknown feed: {$feed}"),
        };
        $query = array_filter([
            'after' => $after,
            'limit' => $limit,
            'latest' => $latest ? 'true' : null,
        ], fn ($v) => $v !== null);

        return $this->request('GET', $path, null, $query);
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $body = null, array $query = []): array
    {
        $url = $this->baseUrl.$path;
        // Чтение не должно подвешивать страницы админки; отправка ждёт дольше (загрузка вложений).
        $pending = $this->http(strtoupper($method) === 'GET' ? 15 : 60);
        $response = match (strtoupper($method)) {
            'GET' => $pending->get($url, $query),
            'POST' => $pending->post($url, $body ?? []),
            'PUT' => $pending->put($url, $body ?? []),
            default => throw new \InvalidArgumentException("Unsupported method: {$method}"),
        };

        if ($response->successful()) {
            return $response->json() ?? [];
        }

        $this->throwFromResponse($response);
    }

    private function throwFromResponse(Response $response): never
    {
        $json = $response->json();
        $error = is_array($json) ? (string) ($json['error'] ?? $response->body()) : $response->body();
        $code = is_array($json) ? ($json['code'] ?? null) : null;
        $retryAfter = is_array($json) ? (isset($json['retryAfter']) ? (int) $json['retryAfter'] : null) : null;
        if ($response->status() === 429 && $retryAfter !== null) {
            $error = "Лимит аккаунта: повторите через {$retryAfter} с";
        }

        throw new ParserMessengerException($error ?: 'Ошибка API парсера', is_string($code) ? $code : null, $retryAfter);
    }

    private function http(int $timeout): PendingRequest
    {
        if (! filled($this->apiKey)) {
            throw new \RuntimeException('API-ключ парсера не задан в центре интеграций.');
        }

        return Http::acceptJson()
            ->withToken((string) $this->apiKey)
            ->connectTimeout(10)
            ->timeout($timeout);
    }

    private function gate(): OutreachGate
    {
        return app(OutreachGate::class);
    }
}
