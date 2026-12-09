<?php

namespace Tests\Feature;

use App\Mail\OfferMail;
use Tests\TestCase;

class OfferMailLayoutTest extends TestCase
{
    public function test_link_paragraphs_become_buttons_and_video_block_points_to_the_offer(): void
    {
        $body = '<h2>Здравствуйте!</h2>'."\n"
            .'<p><a href="https://mirklinik.test/o/ABC" target="_blank" rel="noopener">Открыть страницу клиники</a></p>'."\n"
            .'<p>Текст со <a href="https://mirklinik.test/x" target="_blank" rel="noopener">ссылкой</a>.</p>'."\n"
            .'<p><a href="https://mirklinik.test/o/ABC/demo" target="_blank" rel="noopener">Открыть демо-кабинет</a></p>';

        $mail = new OfferMail(
            subjectLine: 'Тема',
            bodyHtml: $body,
            bodyText: 'Текст',
            unsubscribeUrl: 'https://mirklinik.test/unsubscribe/1',
            stopUrl: 'https://mirklinik.test/o/ABC/stop',
            offerUrl: 'https://mirklinik.test/o/ABC',
        );
        $html = $mail->render();

        $this->assertStringContainsString('background:#caf65a;color:#151613;border:1px solid #caf65a;', $html);
        $this->assertStringContainsString('border:1px solid rgba(21,22,19,0.14);', $html);
        $this->assertSame(2, substr_count($html, 'padding:14px 28px;font:600 15px/1.2 Arial,sans-serif;color:#151613;text-decoration:none;border-radius:999px;">Открыть'));
        $this->assertStringContainsString('<a style="color:#04926f;text-decoration:underline;" href="https://mirklinik.test/x"', $html);
        $this->assertStringContainsString('/media/offer/long-horizontal.jpg', $html);
        $this->assertStringContainsString('Смотреть видео', $html);
        $this->assertStringContainsString('Убрать страницу клиники из каталога', $html);
    }

    public function test_video_block_is_hidden_without_offer_link(): void
    {
        $html = (new OfferMail('Тема', '<p>Текст</p>', 'Текст', 'https://mirklinik.test/unsubscribe/1'))->render();

        $this->assertStringNotContainsString('Смотреть видео', $html);
    }
}
