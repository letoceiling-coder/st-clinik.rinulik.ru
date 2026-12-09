<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Audit;
use App\Services\Offers\MessengerOfferSender;
use App\Services\Parser\ParserMessengerClient;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;

/**
 * Одноразовая ссылка восстановления пароля (стандартный токен Laravel: 60 минут, новый токен отменяет старый)
 * в выбранный подтверждённый канал. Сообщение в мессенджер уходит с аккаунта «МирКлиник».
 */
class RecoveryLinkSender
{
    public function __construct(
        private readonly ParserMessengerClient $client,
        private readonly MessengerOfferSender $messenger,
    ) {}

    /**
     * @param  array{key: string, channel: string, to: string, label: string}  $contact
     */
    public function send(User $user, array $contact, string $source): bool
    {
        $token = Password::broker()->createToken($user);

        try {
            if ($contact['channel'] === 'email') {
                $user->sendPasswordResetNotification($token);
            } else {
                $url = route('password.reset', ['token' => $token, 'email' => $user->email]);
                $text = "МирКлиник: ссылка для восстановления пароля к кабинету клиники:\n{$url}\n\nСсылка действует 60 минут и сработает один раз. Если вы не запрашивали восстановление, просто не открывайте её.";
                $ref = 'auth:reset:'.$user->id.':'.now()->timestamp;
                $profile = fn (string $channel) => $this->messenger->profileId($channel) ?? throw new \RuntimeException("Канал {$channel} не подключён.");
                match ($contact['channel']) {
                    'telegram' => $this->client->sendTelegram($contact['to'], $text, $ref),
                    'whatsapp' => $this->client->sendWhatsapp($profile('whatsapp'), $contact['to'], $text, $ref),
                    'max' => $this->client->sendMax($profile('max'), $contact['to'], $text, $ref),
                    'vk' => $this->client->sendVkProfile($profile('vk'), $contact['to'], $text, $ref),
                };
            }
        } catch (\Throwable $e) {
            Log::warning('password recovery link failed', ['user_id' => $user->id, 'channel' => $contact['channel'], 'error' => $e->getMessage()]);

            return false;
        }

        Audit::log('auth.recovery_link_sent', $user, ['channel' => $contact['channel'], 'source' => $source]);

        return true;
    }
}
