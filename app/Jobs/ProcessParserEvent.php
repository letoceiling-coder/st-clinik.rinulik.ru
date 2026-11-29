<?php

namespace App\Jobs;

use App\Models\ParserEvent;
use App\Services\Offers\MessengerEventHandler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessParserEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $parserEventId)
    {
        $this->afterCommit();
    }

    public function handle(MessengerEventHandler $handler): void
    {
        $event = ParserEvent::query()->find($this->parserEventId);
        if ($event === null) {
            return;
        }

        $handler->handle($event);
    }
}
