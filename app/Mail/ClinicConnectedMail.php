<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Памятка после подключения клиники: как входить в кабинет — по e-mail и паролю или через привязанную соцсеть. */
class ClinicConnectedMail extends Mailable
{
    use Queueable, SerializesModels;

    public const PROVIDER_LABELS = ['yandex' => 'Яндекс ID', 'vk' => 'VK ID', 'max' => 'MAX'];

    /**
     * @param  list<string>  $providers
     */
    public function __construct(
        public string $clinicName,
        public string $email,
        public bool $hasPassword,
        public array $providers = [],
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Клиника «'.$this->clinicName.'» подключена к МирКлиник — как входить в кабинет');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.clinic-connected', with: [
            'loginUrl' => route('login'),
            'cabinetUrl' => route('cabinet.dashboard'),
            'profileUrl' => route('account.profile'),
            'logoUrl' => url('/icons/icon-192.png'),
            'providerLabels' => array_values(array_filter(array_map(fn (string $p) => self::PROVIDER_LABELS[$p] ?? null, $this->providers))),
        ]);
    }
}
