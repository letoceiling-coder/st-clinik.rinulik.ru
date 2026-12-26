<?php

namespace App\Services\Telegram;

use App\Services\IntegrationSettings;
use Illuminate\Support\Str;

/** Проверяет токен, задаёт секрет и команды, устанавливает вебхук. */
class TelegramBotSetup
{
    public function __construct(
        private readonly TelegramBotClient $client,
        private readonly IntegrationSettings $settings,
    ) {}

    /** @return string username бота */
    public function sync(): string
    {
        $username = (string) ($this->client->call('getMe')['username'] ?? '');

        $secret = (string) $this->settings->get('telegram_bot', 'webhook_secret');
        if ($secret === '') {
            $secret = Str::random(48);
            $this->settings->put('telegram_bot', 'webhook_secret', $secret);
        }
        if ($username !== '' && $username !== $this->settings->get('telegram_bot', 'bot_username')) {
            $this->settings->put('telegram_bot', 'bot_username', $username);
        }

        $this->client->call('setMyCommands', ['commands' => [
            ['command' => 'auth_admin', 'description' => 'Запросить доступ к уведомлениям'],
            ['command' => 'links', 'description' => 'Ссылка подключения мессенджеров'],
            ['command' => 'status', 'description' => 'Какие каналы подключены'],
            ['command' => 'test', 'description' => 'Проверить путь клиента'],
            ['command' => 'stop', 'description' => 'Отключить уведомления'],
        ]]);
        $this->client->call('setWebhook', [
            'url' => rtrim((string) config('app.url'), '/').'/webhooks/telegram-bot',
            'secret_token' => $secret,
            'allowed_updates' => ['message'],
        ]);

        return $username;
    }
}
