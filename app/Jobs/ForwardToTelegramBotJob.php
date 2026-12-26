<?php

namespace App\Jobs;

use App\Services\Telegram\TelegramBotNotifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ForwardToTelegramBotJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $title,
        public readonly string $body,
        public readonly ?string $url = null,
    ) {}

    public function handle(TelegramBotNotifier $notifier): void
    {
        $notifier->broadcast($this->title, $this->body, $this->url);
    }
}
