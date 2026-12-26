<?php

namespace App\Services\Telegram;

use App\Models\TelegramBotAdmin;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Audit;
use App\Services\Offers\MessengerOfferSender;
use App\Services\Parser\ParserMessengerClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Команды бота. Всё, кроме заявки на доступ, доступно только после одобрения в админке. */
class TelegramBotConversation
{
    private const LINK_TTL_HOURS = 1;

    public function __construct(
        private readonly TelegramBotClient $client,
        private readonly ParserMessengerClient $parser,
        private readonly MessengerOfferSender $messengers,
        private readonly TelegramBotSimulator $simulator,
    ) {}

    /** @param  array<string, mixed>  $update */
    public function handle(array $update): void
    {
        $updateId = (int) ($update['update_id'] ?? 0);
        // Telegram повторяет обновление, если не дождался ответа.
        if ($updateId > 0 && ! Cache::add("telegram_bot:update:{$updateId}", true, now()->addDay())) {
            return;
        }

        $message = (array) ($update['message'] ?? []);
        $chat = (array) ($message['chat'] ?? []);
        // Только личные чаты: в группе ссылку подключения увидели бы посторонние.
        if (($chat['type'] ?? '') !== 'private') {
            return;
        }

        $chatId = (string) ($chat['id'] ?? '');
        $text = trim((string) ($message['text'] ?? ''));
        $command = strtolower((string) strtok($text, " @\n"));
        if ($chatId === '') {
            return;
        }

        $admin = TelegramBotAdmin::query()->where('chat_id', $chatId)->first();

        try {
            match ($command) {
                '/auth_admin' => $this->requestAccess($chatId, (array) ($message['from'] ?? []), $admin),
                '/links' => $this->approvedOnly($chatId, $admin, fn () => $this->sendLink($chatId, $admin)),
                '/status' => $this->approvedOnly($chatId, $admin, fn () => $this->sendStatus($chatId)),
                '/stop' => $this->approvedOnly($chatId, $admin, fn () => $this->stop($chatId, $admin)),
                '/test' => $this->approvedOnly($chatId, $admin, fn () => $this->simulator->start($chatId)),
                '/testend' => $this->approvedOnly($chatId, $admin, fn () => $this->simulator->stop($chatId)),
                default => $this->other($chatId, $admin, $text),
            };
        } catch (Throwable $e) {
            // error, а не warning: уровень логов на проде не пропускает предупреждения.
            Log::error('telegram_bot.command_failed', ['command' => mb_substr($command, 0, 30), 'error' => $e->getMessage()]);
            try {
                $this->client->send($chatId, 'Не получилось выполнить действие. Ошибка записана в журнал, попробуйте ещё раз позже.');
            } catch (Throwable) {
                // Telegram недоступен — причина уже в журнале.
            }
        }
    }

    private function other(string $chatId, ?TelegramBotAdmin $admin, string $text): void
    {
        if ($admin?->status === TelegramBotAdmin::APPROVED && $text !== '' && ! str_starts_with($text, '/') && $this->simulator->active($chatId)) {
            $this->simulator->reply($chatId, mb_substr($text, 0, 1000));

            return;
        }

        $this->client->send($chatId, $this->help($admin));
    }

    private function help(?TelegramBotAdmin $admin): string
    {
        if ($admin?->status !== TelegramBotAdmin::APPROVED) {
            return "Бот уведомлений МирКлиник.\nЧтобы получить доступ, отправьте /auth_admin — заявку рассмотрит администратор.";
        }

        return "Команды:\n/links — ссылка для подключения мессенджеров\n/status — какие каналы сейчас подключены\n/test — пройти путь клиента: рассылка, ответы, ассистент\n/stop — отключить уведомления";
    }

    /** @param  array<string, mixed>  $from */
    private function requestAccess(string $chatId, array $from, ?TelegramBotAdmin $admin): void
    {
        if ($admin?->status === TelegramBotAdmin::APPROVED) {
            $this->client->send($chatId, 'Доступ уже есть. '.$this->help($admin));

            return;
        }
        // Повторные заявки не чаще раза в час, чтобы отклонённый не заваливал админку.
        if ($admin !== null && $admin->requested_at->gt(now()->subHour())) {
            $this->client->send($chatId, $admin->status === TelegramBotAdmin::PENDING
                ? 'Заявка уже на рассмотрении.'
                : 'Повторную заявку можно отправить через час.');

            return;
        }

        $name = trim(($from['first_name'] ?? '').' '.($from['last_name'] ?? ''));
        $admin = TelegramBotAdmin::query()->updateOrCreate(['chat_id' => $chatId], [
            'username' => mb_substr((string) ($from['username'] ?? ''), 0, 255) ?: null,
            'name' => mb_substr($name, 0, 255) ?: null,
            'status' => TelegramBotAdmin::PENDING,
            'requested_at' => now(),
            'decided_by' => null,
            'decided_at' => null,
        ]);

        $who = trim(($admin->name ?? 'без имени').($admin->username ? ' @'.$admin->username : ''));
        foreach (User::query()->where('role', 'superadmin')->where('status', 'active')->pluck('id') as $userId) {
            UserNotification::query()->create([
                'user_id' => $userId,
                'type' => 'telegram_bot_request',
                'title' => 'Заявка на доступ к боту',
                'body' => "Просит доступ: {$who}.",
                'url' => route('admin.telegram-bot'),
            ]);
        }

        $this->client->send($chatId, 'Заявка отправлена. Сообщу, когда администратор её рассмотрит.');
    }

    private function approvedOnly(string $chatId, ?TelegramBotAdmin $admin, callable $action): void
    {
        if ($admin?->status !== TelegramBotAdmin::APPROVED) {
            $this->client->send($chatId, $this->help($admin));

            return;
        }

        $action();
    }

    private function sendLink(string $chatId, TelegramBotAdmin $admin): void
    {
        if (! $this->parser->configured()) {
            $this->client->send($chatId, 'Парсер не настроен.');

            return;
        }
        if (! Cache::add("telegram_bot:link:{$chatId}", true, now()->addMinutes(5))) {
            $this->client->send($chatId, 'Ссылку можно получать не чаще раза в 5 минут.');

            return;
        }

        try {
            $url = (string) ($this->parser->createConnectLink('МирКлиник (бот)', self::LINK_TTL_HOURS)['url'] ?? '');
        } catch (Throwable $e) {
            Cache::forget("telegram_bot:link:{$chatId}");
            Log::warning('telegram_bot.connect_link_failed', ['error' => $e->getMessage()]);
            $this->client->send($chatId, 'Не удалось получить ссылку, попробуйте позже.');

            return;
        }
        if ($url === '') {
            $this->client->send($chatId, 'Парсер не вернул ссылку.');

            return;
        }

        Audit::log('telegram_bot.connect_link', $admin);
        $this->client->send(
            $chatId,
            'Ссылка подключения мессенджеров, действует '.self::LINK_TTL_HOURS." час. Никому не пересылайте: по ней подключают аккаунт.\n{$url}",
        );
    }

    private function sendStatus(string $chatId): void
    {
        $lines = [];
        foreach (['telegram' => 'Telegram', 'whatsapp' => 'WhatsApp', 'max' => 'MAX', 'vk' => 'ВКонтакте'] as $key => $label) {
            $lines[] = $label.': '.($this->messengers->available($key) !== null ? 'подключён' : 'не подключён');
        }

        $this->client->send($chatId, implode("\n", $lines));
    }

    private function stop(string $chatId, TelegramBotAdmin $admin): void
    {
        $admin->update(['status' => TelegramBotAdmin::REVOKED, 'decided_at' => now()]);
        $this->client->send($chatId, 'Уведомления отключены. Вернуть доступ — новая заявка /auth_admin.');
    }
}
