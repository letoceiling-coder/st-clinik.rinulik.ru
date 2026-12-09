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
     * Абзац из одной ссылки становится кнопкой (первая — лаймовая, остальные — контурные), список — пунктами
     * с лаймовыми галочками. Строку отписки из тела убираем: она есть в подвале письма.
     */
    public static function styleBody(string $html): string
    {
        $font = 'font-family:Arial,Helvetica,sans-serif;';
        $html = (string) preg_replace('~<p>Не хотите получать предложения — отпишитесь:.*?</p>~u', '', $html);

        $buttons = 0;
        $html = (string) preg_replace_callback(
            '~<p><a href="([^"]+)"[^>]*>(.+?)</a></p>~u',
            function (array $m) use (&$buttons): string {
                return self::button($m[1], $m[2], $buttons++ === 0);
            },
            $html,
        );

        $html = (string) preg_replace_callback(
            '~<ul>(.*?)</ul>~su',
            function (array $m) use ($font): string {
                preg_match_all('~<li>(.*?)</li>~su', $m[1], $items);
                $rows = '';
                foreach ($items[1] as $item) {
                    $rows .= '<tr>'
                        .'<td width="28" valign="top" style="padding:2px 0 12px;"><div style="width:20px;height:20px;border-radius:10px;background:#caf65a;'.$font.'font-size:12px;line-height:20px;font-weight:700;text-align:center;color:#151613;">✓</div></td>'
                        .'<td valign="top" style="padding:0 0 12px;'.$font.'font-size:15px;line-height:24px;color:#151613;">'.$item.'</td>'
                        .'</tr>';
                }

                return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:4px 0 8px;">'.$rows.'</table>';
            },
            $html,
        );

        return strtr($html, [
            '<h2>' => '<h2 style="margin:0 0 16px;'.$font.'font-size:26px;line-height:32px;font-weight:700;color:#151613;">',
            '<h3>' => '<h3 style="margin:28px 0 14px;'.$font.'font-size:19px;line-height:26px;font-weight:700;color:#151613;">',
            '<p>' => '<p style="margin:0 0 14px;'.$font.'font-size:15px;line-height:24px;color:#151613;">',
            '<strong>' => '<strong style="font-weight:700;color:#151613;">',
            '<a href=' => '<a style="color:#04926f;text-decoration:underline;" href=',
        ]);
    }

    /** Кнопка таблицей: так её одинаково показывают Яндекс Почта, Mail.ru, Gmail и Outlook. */
    public static function button(string $url, string $label, bool $primary = true): string
    {
        $bg = $primary ? '#caf65a' : '#ffffff';
        $border = $primary ? '#caf65a' : '#d6d6d1';

        return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:22px 0;border-collapse:separate;"><tr>'
            .'<td align="center" bgcolor="'.$bg.'" style="background:'.$bg.';border:1px solid '.$border.';border-radius:999px;mso-padding-alt:14px 30px;">'
            .'<a style="display:inline-block;padding:14px 30px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:20px;font-weight:700;color:#151613;text-decoration:none;border-radius:999px;" href="'.$url.'" target="_blank">'
            .$label.'</a></td></tr></table>';
    }

    public function headers(): Headers
    {
        return new Headers(text: [
            'List-Unsubscribe' => "<{$this->unsubscribeUrl}>",
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]);
    }
}
