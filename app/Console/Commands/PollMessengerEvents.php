<?php

namespace App\Console\Commands;

use App\Models\ParserEvent;
use App\Services\Offers\MessengerEventHandler;
use App\Services\Parser\ParserMessengerClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class PollMessengerEvents extends Command
{
    protected $signature = 'parser:poll-messenger-events';

    protected $description = 'Забирает события мессенджеров парсера (fallback к webhook)';

    public function handle(ParserMessengerClient $client, MessengerEventHandler $handler): int
    {
        if (! $client->configured()) {
            return self::SUCCESS;
        }

        foreach (['telegram', 'vk', 'max', 'whatsapp'] as $feed) {
            try {
                $this->pollFeed($client, $handler, $feed);
            } catch (Throwable $e) {
                $this->warn("{$feed}: ".$e->getMessage());
            }
        }

        return self::SUCCESS;
    }

    private function pollFeed(ParserMessengerClient $client, MessengerEventHandler $handler, string $feed): void
    {
        $cursorKey = "parser:events:cursor:{$feed}";
        $after = Cache::get($cursorKey);

        if ($after === null) {
            $page = $client->events($feed, null, 1, true);
            $next = $page['next'] ?? null;
            if ($next !== null) {
                Cache::forever($cursorKey, $next);
            }

            return;
        }

        while (true) {
            $page = $client->events($feed, (int) $after, 100);
            $events = $page['events'] ?? [];
            if (! is_array($events) || $events === []) {
                break;
            }
            foreach ($events as $event) {
                if (! is_array($event)) {
                    continue;
                }
                $eventId = (string) ($event['id'] ?? '');
                if ($eventId === '') {
                    continue;
                }
                $row = ParserEvent::query()->firstOrCreate(
                    ['event_id' => $eventId],
                    [
                        'seq' => isset($event['seq']) ? (int) $event['seq'] : null,
                        'type' => (string) ($event['type'] ?? 'unknown'),
                        'source' => 'poll',
                        'payload' => $event,
                    ],
                );
                if ($row->wasRecentlyCreated) {
                    try {
                        $handler->handle($row);
                    } catch (Throwable $e) {
                        $this->warn("{$feed} {$eventId}: ".$e->getMessage());
                    }
                }
            }
            $next = $page['next'] ?? null;
            if ($next === null) {
                break;
            }
            $after = $next;
            Cache::forever($cursorKey, $after);
            if (count($events) < 100) {
                break;
            }
        }
    }
}
