<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Уведомление о смене пароля: если меняли не вы — пишите в поддержку. */
class PasswordChangedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $loginUrl, public string $supportUrl) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Пароль на МирКлиник изменён');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.password-changed');
    }
}
