<?php

namespace App\Services\Telegram;

use App\Services\Assistant\OpenRouterProxy;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Telegram Bot API. Токен стоит в адресе запроса, поэтому наружу уходят только обезличенные ошибки.
 * IPv6 до api.telegram.org с сервера не доходит — только IPv4.
 */
class TelegramBotClient
{
    public function configured(): bool
    {
        return filled(config('services.telegram_bot.token'));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed> поле result ответа
     */
    public function call(string $method, array $params = []): array
    {
        $token = (string) config('services.telegram_bot.token');
        if ($token === '') {
            throw new RuntimeException('Не задан токен бота Telegram.');
        }

        try {
            // Напрямую связь с Telegram с сервера рвётся, поэтому запросы идут через те же прокси, что и OpenRouter.
            $response = app(OpenRouterProxy::class)->send(
                fn () => $this->http(),
                fn (PendingRequest $http) => $http->post("https://api.telegram.org/bot{$token}/{$method}", $params),
            );
        } catch (Throwable $e) {
            throw new RuntimeException('Telegram не ответил: '.mb_substr(str_replace($token, '***', $e->getMessage()), 0, 200));
        }

        if (! $response->successful() || $response->json('ok') !== true) {
            throw new RuntimeException('Telegram отклонил запрос: '.(string) $response->json('description', 'HTTP '.$response->status()));
        }

        $result = $response->json('result');

        return is_array($result) ? $result : [];
    }

    /**
     * @param  list<list<array<string, string>>>  $buttons  кнопки под сообщением
     * @param  list<list<string>>|null  $keyboard  клавиатура ответов; пустой список убирает её
     */
    public function send(string $chatId, string $text, array $buttons = [], ?array $keyboard = null): void
    {
        $params = [
            'chat_id' => $chatId,
            'text' => mb_substr($text, 0, 4000),
            'link_preview_options' => ['is_disabled' => true],
        ];
        if ($buttons !== []) {
            $params['reply_markup'] = ['inline_keyboard' => $buttons];
        }

        if ($keyboard === []) {
            $params['reply_markup'] = ['remove_keyboard' => true];
        } elseif ($keyboard !== null) {
            $params['reply_markup'] = [
                'keyboard' => array_map(fn (array $row): array => array_map(fn (string $label): array => ['text' => $label], $row), $keyboard),
                'resize_keyboard' => true,
            ];
        }

        $this->call('sendMessage', $params);
    }

    private function http(): PendingRequest
    {
        return Http::timeout(15)->withOptions(['force_ip_resolve' => 'v4'])->acceptJson()->asJson();
    }
}
