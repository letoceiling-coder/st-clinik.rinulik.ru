<?php

namespace App\Services\Telegram;

use App\Models\Offer;
use App\Services\Offers\MessengerEventHandler;
use App\Services\Offers\MessengerOfferSender;
use App\Services\Offers\ReplyDraftService;
use App\Support\ClinicAutoReply;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Проверка пути клиента в боте: администратор играет клинику и получает те же тексты и ответы ассистента.
 * Настоящие клиники, кампании, стоп-лист и уведомления операторам не затрагиваются.
 */
class TelegramBotSimulator
{
    private const TTL_MINUTES = 60;

    private const MAX_TURNS = 30;

    public const SILENCE = 'Клиника молчит';

    private const KEYBOARD = [
        ['Присылайте, да', 'Регистрация бесплатно, а что потом?'],
        ['Нам это не интересно', self::SILENCE],
        ['/testend'],
    ];

    public function __construct(
        private readonly TelegramBotClient $client,
        private readonly MessengerOfferSender $sender,
        private readonly MessengerEventHandler $events,
        private readonly ReplyDraftService $replies,
    ) {}

    public function active(string $chatId): bool
    {
        return Cache::has($this->key($chatId));
    }

    public function start(string $chatId): void
    {
        $offer = Offer::query()->with(['clinic', 'templateVersion.template'])->latest('id')->first();
        if ($offer === null || $offer->clinic === null) {
            $this->client->send($chatId, 'Нет ни одного КП — сначала создайте КП в админке.');

            return;
        }
        $first = $this->sender->composeText($offer, null, 'telegram');

        $this->save($chatId, [
            'clinic' => $offer->clinic->name,
            'first' => $first,
            // Только просмотр: личная ссылка дала бы проверяющему подтвердить или удалить настоящую клинику.
            'link' => route('offer.preview', ['code' => $offer->short_code]),
            'history' => [['role' => 'assistant', 'content' => $first]],
            'video' => false,
            'silent' => 0,
            'turns' => 0,
        ]);

        $this->note($chatId, "Проверка пути клиента на примере «{$offer->clinic->name}». Вы — клиника: отвечайте кнопками или своим текстом. Ниже первое сообщение рассылки.");
        $this->client->send($chatId, $first, [], self::KEYBOARD);
    }

    public function stop(string $chatId): void
    {
        Cache::forget($this->key($chatId));
        $this->client->send($chatId, 'Проверка закончена.', [], []);
    }

    public function reply(string $chatId, string $text): void
    {
        $state = Cache::get($this->key($chatId));
        if (! is_array($state)) {
            return;
        }
        if (++$state['turns'] > self::MAX_TURNS) {
            $this->note($chatId, 'В одной проверке не больше '.self::MAX_TURNS.' сообщений. Начните заново: /test.');
            $this->stop($chatId);

            return;
        }

        if ($text === self::SILENCE) {
            $this->silence($chatId, $state);

            return;
        }
        if (ClinicAutoReply::matches($text) && ! $this->events->isRefusal($text)) {
            $this->note($chatId, 'Распознан автоответ клиники: система его не считает откликом и ничего не отвечает.');
            $this->save($chatId, $state);

            return;
        }
        if ($this->events->isRefusal($text)) {
            $this->note($chatId, 'Это отказ: клиника попадает в стоп-лист, цепочка останавливается, менеджер получает уведомление. Ответ клинике не отправляется.');
            $this->stop($chatId);

            return;
        }

        $state['history'][] = ['role' => 'user', 'content' => $text];
        if (! $state['video'] && ! str_contains($text, '?')) {
            $this->sendOfferStep($chatId, $state);

            return;
        }
        $this->answer($chatId, $state);
    }

    /** @param  array<string, mixed>  $state */
    private function sendOfferStep(string $chatId, array $state): void
    {
        $text = strtr((string) config('outreach.reply_video.text'), [
            '{org.name}' => $state['clinic'],
            '{offer_link}' => $state['link'] ?? url('/'),
            '{stop_link}' => '(личная ссылка отказа клиники)',
            '{faq_link}' => route('alias.faq'),
        ]);
        try {
            $this->client->call('sendVideo', ['chat_id' => $chatId, 'video' => url((string) config('outreach.reply_video.path'))]);
        } catch (Throwable $e) {
            Log::warning('telegram_bot.sim_video_failed', ['error' => $e->getMessage()]);
            $this->note($chatId, 'Ролик отправить не удалось, клинике он уходит вместе с этим текстом.');
        }
        $this->client->send($chatId, $text, [], self::KEYBOARD);
        $this->note($chatId, 'Так клиника получает страницу после согласия. В проверке вместо личной ссылки — предпросмотр страницы. Теперь задайте вопрос.');

        $state['video'] = true;
        $state['history'][] = ['role' => 'assistant', 'content' => $text];
        $this->save($chatId, $state);
    }

    /** @param  array<string, mixed>  $state */
    private function answer(string $chatId, array $state): void
    {
        $result = $this->replies->preview($state['history']);
        $text = $result['answer'] ?? ReplyDraftService::handoffText();

        $this->client->send($chatId, $text, [], self::KEYBOARD);
        if ($result['answer'] === null) {
            $this->note($chatId, "Передано оператору. Причина: {$result['reason']}. В настоящем диалоге администраторы получат уведомление с названием клиники и вопросом.");
        }

        $state['history'][] = ['role' => 'assistant', 'content' => $text];
        $this->save($chatId, $state);
    }

    /** @param  array<string, mixed>  $state */
    private function silence(string $chatId, array $state): void
    {
        $labels = ['telegram' => 'Telegram', 'whatsapp' => 'WhatsApp', 'max' => 'MAX', 'vk' => 'ВКонтакте'];
        $next = array_values((array) config('outreach.chain.priority'))[++$state['silent']] ?? null;
        $hours = (int) config('outreach.chain.step_delay_hours', 72);

        if ($next === null) {
            $this->note($chatId, 'Каналы закончились: больше клинике ничего не отправляется.');
            $this->stop($chatId);

            return;
        }

        $this->note($chatId, "Если клиника молчит {$hours} ч и у неё есть ".($labels[$next] ?? $next).', туда уйдёт первое сообщение:');
        $this->client->send($chatId, (string) $state['first'], [], self::KEYBOARD);
        $this->save($chatId, $state);
    }

    /** Служебное пояснение проверяющему — клиника его не видит. */
    private function note(string $chatId, string $text): void
    {
        $this->client->send($chatId, 'ℹ️ '.$text);
    }

    /** @param  array<string, mixed>  $state */
    private function save(string $chatId, array $state): void
    {
        $state['history'] = array_slice($state['history'], -12);
        Cache::put($this->key($chatId), $state, now()->addMinutes(self::TTL_MINUTES));
    }

    private function key(string $chatId): string
    {
        return "telegram_bot:sim:{$chatId}";
    }
}
