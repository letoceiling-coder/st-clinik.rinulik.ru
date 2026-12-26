<?php

namespace App\Notifications;

use App\Notifications\Channels\TelegramBotChannel;
use App\Services\Notifications\NotificationPreferenceService;
use App\Services\Telegram\TelegramBotNotifier;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Сбой системы — суперадминам в MAX и на почту (если подключены). Отправляется сразу, без очереди:
 * при сломанной очереди уведомление иначе не дошло бы.
 */
class SystemAlertNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly string $title,
        private readonly string $body,
        private readonly string $path = '/admin/system',
        private readonly string $actionLabel = 'Состояние системы',
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        $available = app(NotificationPreferenceService::class)->availableOutboundChannels($notifiable);

        return array_values(array_filter([
            app(TelegramBotNotifier::class)->enabled() ? TelegramBotChannel::class : null,
            in_array('max', $available, true) ? 'max' : null,
            in_array('email', $available, true) ? 'logged_mail' : null,
        ]));
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->title)
            ->line($this->body)
            ->action($this->actionLabel, url($this->path));
    }

    /** @return array{string, string, string} */
    public function toTelegramBot(): array
    {
        return [$this->title, $this->body, url($this->path)];
    }

    public function toMax(object $notifiable): string
    {
        return $this->title."\n\n".$this->body."\n\n".url($this->path);
    }
}
