<?php

namespace App\Notifications;

use App\Services\Notifications\NotificationPreferenceService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Новое обращение о персональных данных — сотрудникам платформы в MAX и на почту (если подключены).
 * Имя, контакт и текст не отправляем: они открываются только в админке.
 */
class PrivacyRequestNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly int $requestId) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        $available = app(NotificationPreferenceService::class)->availableOutboundChannels($notifiable);

        return array_values(array_filter([
            in_array('max', $available, true) ? 'max' : null,
            in_array('email', $available, true) ? 'logged_mail' : null,
        ]));
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->title())
            ->line('Поступило обращение о персональных данных. Срок ответа ограничен законом.')
            ->action('Открыть обращения', url('/admin/privacy-requests'));
    }

    public function toMax(object $notifiable): string
    {
        return $this->title()."\n\n".url('/admin/privacy-requests');
    }

    private function title(): string
    {
        return "Обращение о персональных данных №{$this->requestId}";
    }
}
