<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;

/** Письмо с КП: HTML и текстовая версия, отписка в один клик (RFC 8058), пиксель открытия. */
class OfferMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $subjectLine,
        public string $bodyHtml,
        public string $bodyText,
        public string $unsubscribeUrl,
        public ?string $pixelUrl = null,
        public ?string $preheader = null,
        public ?string $stopUrl = null,
        public ?string $offerUrl = null,
    ) {}

    public function envelope(): Envelope
    {
        $from = config('services.mail_offers.from_address') ?: config('mail.from.address');

        return new Envelope(
            from: new Address((string) $from, (string) (config('services.mail_offers.from_name') ?: config('app.name'))),
            subject: $this->subjectLine,
        );
    }

    public function content(): Content
    {
        return new Content(view: 'mail.offer', text: 'mail.offer-text', with: [
            'styledBody' => self::styleBody($this->bodyHtml),
            'logoUrl' => url('/icons/icon-192.png'),
            'posterUrl' => url('/media/offer/long-horizontal.jpg'),
        ]);
    }

    /**
     * Встроенные стили для HTML из OfferRenderer::toHtml: почтовые клиенты часто вырезают <style>.
     * Абзац из одной ссылки становится кнопкой: первая — основная (лайм), остальные — контурные.
     */
    public static function styleBody(string $html): string
    {
        $buttons = 0;
        $html = (string) preg_replace_callback(
            '~<p><a href="([^"]+)"[^>]*>(.+?)</a></p>~u',
            function (array $m) use (&$buttons): string {
                $primary = $buttons++ === 0;
                $style = $primary
                    ? 'background:#caf65a;color:#151613;border:1px solid #caf65a;'
                    : 'background:#ffffff;color:#151613;border:1px solid rgba(21,22,19,0.14);';

                return '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:20px 0;"><tr><td style="border-radius:999px;'.$style.'">'
                    .'<a href="'.$m[1].'" style="display:inline-block;padding:14px 28px;font:600 15px/1.2 Arial,sans-serif;color:#151613;text-decoration:none;border-radius:999px;">'.$m[2].'</a>'
                    .'</td></tr></table>';
            },
            $html,
        );

        return strtr($html, [
            '<h2>' => '<h2 style="margin:0 0 16px;font:700 26px/1.25 Arial,sans-serif;color:#151613;">',
            '<h3>' => '<h3 style="margin:28px 0 12px;font:700 18px/1.3 Arial,sans-serif;color:#151613;">',
            '<p>' => '<p style="margin:0 0 14px;font:400 15px/1.6 Arial,sans-serif;color:#151613;">',
            '<ul>' => '<ul style="margin:0 0 14px;padding:0 0 0 20px;font:400 15px/1.6 Arial,sans-serif;color:#151613;">',
            '<li>' => '<li style="margin:0 0 8px;">',
            '<a href=' => '<a style="color:#04926f;text-decoration:underline;" href=',
        ]);
    }

    public function headers(): Headers
    {
        return new Headers(text: [
            'List-Unsubscribe' => "<{$this->unsubscribeUrl}>",
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]);
    }
}
