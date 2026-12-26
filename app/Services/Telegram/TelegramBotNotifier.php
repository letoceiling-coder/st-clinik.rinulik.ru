<?php

namespace App\Services\Telegram;

use App\Models\TelegramBotAdmin;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Пересылает уведомления администраторов одобренным получателям бота. */
class TelegramBotNotifier
{
    public function __construct(private readonly TelegramBotClient $client) {}

    public function enabled(): bool
    {
        return $this->client->configured()
            && TelegramBotAdmin::query()->where('status', TelegramBotAdmin::APPROVED)->exists();
    }

    public function broadcast(string $title, string $body, ?string $url = null): void
    {
        if (! $this->enabled()) {
            return;
        }
        // Одно событие создаёт уведомление каждому администратору и ещё системное — в бот уходит один раз.
        if (! Cache::add('telegram_bot:sent:'.md5($title.'|'.$body), true, now()->addMinutes(10))) {
            return;
        }

        $text = $title."\n\n".$this->maskPhones($body);
        if (filled($url)) {
            $text .= "\n\n".(str_starts_with((string) $url, 'http') ? $url : url((string) $url));
        }

        foreach (TelegramBotAdmin::query()->where('status', TelegramBotAdmin::APPROVED)->pluck('chat_id') as $chatId) {
            try {
                $this->client->send((string) $chatId, $text);
            } catch (Throwable $e) {
                Log::warning('telegram_bot.send_failed', ['error' => $e->getMessage()]);
            }
        }
    }

    /** Телефоны пациентов и клиник не уходят в сторонний сервис целиком: полный номер есть в админке. */
    private function maskPhones(string $text): string
    {
        return (string) preg_replace_callback(
            '/(?<!\d)(\+7|8)[\s\-()]*(\d[\s\-()]*){10}(?!\d)/',
            fn (array $m): string => '+7 *** ***-'.substr((string) preg_replace('/\D/', '', $m[0]), -4),
            $text,
        );
    }
}
