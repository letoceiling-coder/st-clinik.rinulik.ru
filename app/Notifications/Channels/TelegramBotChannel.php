<?php

namespace App\Notifications\Channels;

use App\Notifications\SystemAlertNotification;
use App\Services\Telegram\TelegramBotNotifier;

class TelegramBotChannel
{
    public function __construct(private readonly TelegramBotNotifier $notifier) {}

    public function send(object $notifiable, SystemAlertNotification $notification): void
    {
        $this->notifier->broadcast(...$notification->toTelegramBot());
    }
}
