<?php

namespace Tests\Unit;

use App\Support\ClinicAutoReply;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ClinicAutoReplyTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function autoReplies(): array
    {
        return [
            'administrator will answer' => ['Спасибо за обращение в "Клиника Доктора"! Администратор ответит вам в ближайшее время!'],
            'you have contacted' => ['Здравствуйте! Вы обратились в стоматологическую клинику. Напишите ваш вопрос.'],
            'how can we help' => ['Спасибо за обращение в СИТИ-МЕД! Чем мы можем вам помочь?'],
            'channel subscription' => ['Благодарим за то, что подписались на наш телеграмм-канал!'],
            'we will answer soon' => ['Здравствуйте! Спасибо, что написали. Мы скоро ответим.'],
            'thanks with you' => ['Благодарим вас за обращение в стоматологическую клинику Smile'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function humanReplies(): array
    {
        return [
            'send it' => ['Здравствуйте. Да. Присылайте.'],
            'question' => ['Регистрация бесплатно, а что потом? Какая Вам от нас выгода?'],
            'greeting' => ['здравствуйте'],
            'accepted' => ['Принято'],
            'thanks and send' => ['Спасибо за обращение, пришлите информацию'],
        ];
    }

    #[DataProvider('autoReplies')]
    public function test_clinic_template_is_an_auto_reply(string $text): void
    {
        $this->assertTrue(ClinicAutoReply::matches($text));
    }

    #[DataProvider('humanReplies')]
    public function test_person_is_not_an_auto_reply(string $text): void
    {
        $this->assertFalse(ClinicAutoReply::matches($text));
    }
}
