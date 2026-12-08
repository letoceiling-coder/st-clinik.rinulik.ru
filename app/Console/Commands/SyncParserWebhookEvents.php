<?php

namespace App\Console\Commands;

use App\Services\Parser\ParserMessengerClient;
use Illuminate\Console\Command;
use Throwable;

class SyncParserWebhookEvents extends Command
{
    protected $signature = 'parser:sync-webhook-events';

    protected $description = 'Синхронизирует список событий вебхука парсера без смены секрета';

    public function handle(ParserMessengerClient $client): int
    {
        if (! $client->configured()) {
            $this->error('Парсер не настроен.');

            return self::FAILURE;
        }

        try {
            $current = $client->webhook();
            $url = (string) (($current['webhook']['url'] ?? $current['url'] ?? '') ?: url('/webhooks/parser'));
            $result = $client->putWebhook($url, false, null, ParserMessengerClient::WEBHOOK_EVENTS);
            $events = $result['webhook']['events'] ?? $result['events'] ?? [];
            $this->line(is_array($events) ? implode(', ', $events) : (string) json_encode($events, JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
