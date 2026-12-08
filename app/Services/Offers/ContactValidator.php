<?php

namespace App\Services\Offers;

use App\Models\OrganizationContact;
use App\Rules\RussianPhone;
use App\Services\Parser\ParserMessengerClient;
use App\Services\Parser\ParserMessengerException;
use Illuminate\Http\Client\ConnectionException;

class ContactValidator
{
    private const FINAL_STATUSES = ['ok', 'not_found', 'bot', 'service', 'invalid'];

    private const NICK_PATTERN = '/^[A-Za-z][A-Za-z0-9_]{4,31}$/';

    public function __construct(
        private readonly DnsChecker $dns,
        private readonly ParserMessengerClient $client,
    ) {}

    /**
     * @return array{status: string, note: string|null, normalized: string|null}
     */
    public function syntax(string $channel, string $value): array
    {
        $value = trim($value);

        return match ($channel) {
            'telegram' => $this->syntaxTelegram($value),
            'max' => $this->syntaxMax($value),
            'vk' => $this->syntaxVk($value),
            'email' => $this->syntaxEmail($value),
            default => ['status' => 'unchecked', 'note' => null, 'normalized' => $value !== '' ? $value : null],
        };
    }

    /**
     * @return array{status: string, note: string|null}
     */
    public function remote(string $channel, string $normalized): array
    {
        if ($channel === 'email') {
            return $this->remoteEmail($normalized);
        }
        if (! $this->client->configured()) {
            return ['status' => 'unchecked', 'note' => 'Парсер не настроен'];
        }

        try {
            return match ($channel) {
                'telegram' => $this->remoteTelegram($normalized),
                'max' => $this->remoteMax($normalized),
                'vk' => $this->remoteVk($normalized),
                default => ['status' => 'unchecked', 'note' => null],
            };
        } catch (ParserMessengerException|ConnectionException|\Throwable $e) {
            return ['status' => 'unchecked', 'note' => 'не удалось проверить: '.$e->getMessage()];
        }
    }

    public function check(OrganizationContact $contact, bool $remote = true): OrganizationContact
    {
        $channel = $this->typeToChannel((string) $contact->type);
        if ($channel === null) {
            return $contact;
        }

        if ($this->shouldSkipRemote($contact)) {
            return $contact;
        }

        $syntax = $this->syntax($channel, (string) $contact->value);
        $status = $syntax['status'];
        $note = $syntax['note'];
        $normalized = $syntax['normalized'];

        if ($status === 'unchecked' && $remote && $normalized !== null) {
            $remoteResult = $this->remote($channel, $normalized);
            $status = $remoteResult['status'];
            $note = $remoteResult['note'] ?? $note;
        }

        $contact->forceFill([
            'check_status' => $status,
            'check_note' => $note,
            'checked_at' => now(),
        ])->save();

        return $contact;
    }

    /**
     * @return array{status: string, note: string|null, normalized: string|null}
     */
    public function checkValue(string $channel, string $value, bool $remote = true): array
    {
        $syntax = $this->syntax($channel, $value);
        $status = $syntax['status'];
        $note = $syntax['note'];
        $normalized = $syntax['normalized'];

        if ($status === 'unchecked' && $remote && $normalized !== null) {
            $remoteResult = $this->remote($channel, $normalized);
            $status = $remoteResult['status'];
            $note = $remoteResult['note'] ?? $note;
        }

        return ['status' => $status, 'note' => $note, 'normalized' => $normalized];
    }

    /**
     * @return array{status: string, note: string|null, normalized: string|null}
     */
    private function syntaxTelegram(string $value): array
    {
        if ($value === '') {
            return ['status' => 'invalid', 'note' => 'Пустой контакт', 'normalized' => null];
        }

        // Ссылки вида t.me/79001234567 или t.me/+7(900)123-45-67 — это номер телефона, а не ник.
        $path = (string) preg_replace('#^(https?://)?(www\.)?(t|telegram)\.me/#i', '', $value);
        if ($path !== $value && preg_match('/^[\d+()\s-]{10,20}$/', urldecode($path)) === 1) {
            $value = urldecode($path);
        }
        if (preg_match('#^s/#i', $path) === 1) {
            return ['status' => 'invalid', 'note' => 'ссылка на канал, не личный контакт', 'normalized' => null];
        }

        if (RussianPhone::isValid($value)) {
            $phone = RussianPhone::normalize($value);

            return preg_match('/^\+79\d{9}$/', $phone) === 1
                ? ['status' => 'unchecked', 'note' => null, 'normalized' => $phone]
                : ['status' => 'invalid', 'note' => 'Нужен мобильный номер +79…', 'normalized' => null];
        }

        $nick = $this->parseTelegramNick($value);
        if ($nick === null) {
            return ['status' => 'invalid', 'note' => 'Неверный формат Telegram', 'normalized' => null];
        }

        if ($this->isTelegramInvite($value)) {
            return ['status' => 'invalid', 'note' => 'ссылка-приглашение, не личный контакт', 'normalized' => null];
        }

        if (preg_match('/bot$/i', $nick) === 1) {
            return ['status' => 'bot', 'note' => 'бот клиники — не читает сообщения', 'normalized' => '@'.$nick];
        }

        if ($this->inDenylist('telegram', strtolower($nick))) {
            return ['status' => 'service', 'note' => 'служебная ссылка агрегатора', 'normalized' => '@'.$nick];
        }

        if (preg_match(self::NICK_PATTERN, $nick) !== 1) {
            return ['status' => 'invalid', 'note' => 'Неверный ник Telegram', 'normalized' => null];
        }

        return ['status' => 'unchecked', 'note' => null, 'normalized' => '@'.$nick];
    }

    /**
     * @return array{status: string, note: string|null, normalized: string|null}
     */
    private function syntaxMax(string $value): array
    {
        if (preg_match('/max\.ru|_bot/i', $value) === 1) {
            return ['status' => 'invalid', 'note' => 'ссылка MAX не подходит, нужен мобильный номер', 'normalized' => null];
        }

        if (! RussianPhone::isValid($value)) {
            return ['status' => 'invalid', 'note' => 'Нужен российский мобильный номер', 'normalized' => null];
        }

        $phone = RussianPhone::normalize($value);
        if (preg_match('/^\+79\d{9}$/', $phone) !== 1) {
            return ['status' => 'invalid', 'note' => 'городской номер — в MAX его нет', 'normalized' => null];
        }

        return ['status' => 'unchecked', 'note' => null, 'normalized' => $phone];
    }

    /**
     * @return array{status: string, note: string|null, normalized: string|null}
     */
    private function syntaxVk(string $value): array
    {
        $parsed = $this->parseVkPeer($value);
        if ($parsed === null) {
            return ['status' => 'invalid', 'note' => 'Неверный формат ВКонтакте', 'normalized' => null];
        }

        if ($this->isVkInvalidPath($parsed['name'])) {
            return ['status' => 'invalid', 'note' => 'Неверный путь ВКонтакте', 'normalized' => null];
        }

        $name = $parsed['name'];
        if ($this->isVkCommunity($name, $value)) {
            return ['status' => 'invalid', 'note' => 'сообщество ВКонтакте — пишем только личным страницам', 'normalized' => null];
        }

        if ($this->inDenylist('vk', strtolower($name))) {
            return ['status' => 'service', 'note' => 'служебная ссылка агрегатора', 'normalized' => 'vk.com/'.$name];
        }

        if (preg_match('/^[A-Za-z0-9_.]{2,64}$/', $name) !== 1) {
            return ['status' => 'invalid', 'note' => 'Неверный идентификатор ВКонтакте', 'normalized' => null];
        }

        return ['status' => 'unchecked', 'note' => null, 'normalized' => 'vk.com/'.$name];
    }

    /**
     * @return array{status: string, note: string|null, normalized: string|null}
     */
    private function syntaxEmail(string $value): array
    {
        $email = strtolower(trim($value));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ['status' => 'invalid', 'note' => 'Некорректный email', 'normalized' => null];
        }

        [$local, $domain] = explode('@', $email, 2);
        $deny = config('outreach.service_contacts.email', []);
        if (in_array($domain, $deny['domains'] ?? [], true) || in_array($local, $deny['local_parts'] ?? [], true)) {
            return ['status' => 'service', 'note' => 'служебный адрес', 'normalized' => $email];
        }

        // MX проверяется только в remote(): синтаксис вызывается при сборке кампаний и не должен ходить в DNS.
        return ['status' => 'unchecked', 'note' => null, 'normalized' => $email];
    }

    /** @return array{status: string, note: string|null} */
    private function remoteEmail(string $email): array
    {
        $domain = (string) substr((string) strrchr($email, '@'), 1);

        return $this->dns->hasMail($domain)
            ? ['status' => 'ok', 'note' => null]
            : ['status' => 'not_found', 'note' => 'у домена нет почтового сервера'];
    }

    /** @return array{status: string, note: string|null} */
    private function remoteTelegram(string $normalized): array
    {
        if (str_starts_with($normalized, '+')) {
            $response = $this->client->telegramPhone($normalized);

            return ($response['exists'] ?? false) === true
                ? ['status' => 'ok', 'note' => null]
                : ['status' => 'not_found', 'note' => 'Номер не найден в Telegram'];
        }

        $to = ltrim($normalized, '@');
        try {
            $response = $this->client->telegramResolve($to);
        } catch (ParserMessengerException $e) {
            if ($e->apiCode === 'NOT_FOUND' || str_contains(strtolower($e->getMessage()), '404')) {
                return ['status' => 'not_found', 'note' => 'Контакт не найден'];
            }
            throw $e;
        }

        $type = strtolower((string) ($response['peer']['type'] ?? $response['type'] ?? 'user'));

        return match ($type) {
            'user' => ['status' => 'ok', 'note' => null],
            'bot' => ['status' => 'bot', 'note' => 'бот клиники — не читает сообщения'],
            'channel', 'group', 'supergroup' => ['status' => 'invalid', 'note' => 'канал/группа — личные сообщения не доходят'],
            default => ['status' => 'unchecked', 'note' => null],
        };
    }

    /** @return array{status: string, note: string|null} */
    private function remoteMax(string $normalized): array
    {
        $profileId = app(MessengerOfferSender::class)->profileId('max');
        if ($profileId === null) {
            return ['status' => 'unchecked', 'note' => 'MAX не подключён'];
        }

        $response = $this->client->maxPhone($profileId, $normalized);

        return ($response['exists'] ?? false) === true
            ? ['status' => 'ok', 'note' => null]
            : ['status' => 'not_found', 'note' => 'Номер не найден в MAX'];
    }

    /** @return array{status: string, note: string|null} */
    private function remoteVk(string $normalized): array
    {
        $peer = preg_replace('#^vk\.com/#', '', $normalized) ?? $normalized;

        // /vk/resolve работает только с подключённым сообществом; у нас личный профиль — проверяем через него.
        $profileId = app(MessengerOfferSender::class)->profileId('vk');
        if ($profileId === null) {
            return ['status' => 'unchecked', 'note' => 'Профиль ВКонтакте не подключён'];
        }

        // Человек: можно ли написать в личку.
        $person = $this->client->vkPeople($profileId, $peer)['people'][0] ?? null;
        if (is_array($person)) {
            return (int) ($person['can_write_private_message'] ?? 0) === 1
                ? ['status' => 'ok', 'note' => null]
                : ['status' => 'invalid', 'note' => 'закрыты личные сообщения'];
        }

        if ($this->isVkCommunity($peer, $normalized)) {
            return ['status' => 'invalid', 'note' => 'сообщество ВКонтакте — пишем только личным страницам'];
        }

        $groupId = preg_replace('/^(club|public)(\d+)$/', '$2', $peer) ?? $peer;
        try {
            $group = $this->client->vkCall($profileId, 'groups.getById', ['group_id' => $groupId, 'fields' => 'can_message'])['response']['groups'][0] ?? null;
        } catch (ParserMessengerException $e) {
            if ($e->apiCode === 'BAD_REQUEST' || $e->apiCode === 'NOT_FOUND') {
                return ['status' => 'not_found', 'note' => 'страница ВКонтакте не найдена'];
            }
            throw $e;
        }
        if (is_array($group)) {
            return ['status' => 'invalid', 'note' => 'сообщество ВКонтакте — пишем только личным страницам'];
        }

        return ['status' => 'not_found', 'note' => 'страница ВКонтакте не найдена'];
    }

    private function shouldSkipRemote(OrganizationContact $contact): bool
    {
        if ($contact->checked_at === null || ! in_array((string) $contact->check_status, self::FINAL_STATUSES, true)) {
            return false;
        }

        $days = (int) config('outreach.recheck_days', 30);

        return $contact->checked_at->greaterThan(now()->subDays($days));
    }

    private function typeToChannel(string $type): ?string
    {
        return match ($type) {
            'telegram', 'max', 'vk', 'email' => $type,
            default => null,
        };
    }

    private function inDenylist(string $channel, string $handle): bool
    {
        $list = config("outreach.service_contacts.{$channel}", []);

        return in_array($handle, $list, true);
    }

    private function isTelegramInvite(string $value): bool
    {
        $path = $this->urlPath($value);
        if ($path === null) {
            return false;
        }

        return preg_match('#^\+#', $path) === 1
            || str_starts_with($path, 'joinchat/')
            || str_starts_with($path, 'c/');
    }

    private function parseTelegramNick(string $value): ?string
    {
        if (preg_match('/^@?([A-Za-z][A-Za-z0-9_]{1,31})$/', $value, $m)) {
            return $m[1];
        }

        $path = $this->urlPath($value);
        if ($path !== null && preg_match('#^([A-Za-z][A-Za-z0-9_]{1,31})#', $path, $m)) {
            return $m[1];
        }

        return null;
    }

    /** @return array{name: string}|null */
    private function parseVkPeer(string $value): ?array
    {
        if (preg_match('/^id\d+$/i', $value)) {
            return ['name' => $value];
        }
        if (preg_match('/^(club|public)\d+$/i', $value)) {
            return ['name' => $value];
        }

        $path = $this->urlPath($value);
        if ($path !== null) {
            $path = trim($path, '/');

            return $path !== '' ? ['name' => explode('/', $path)[0]] : null;
        }

        if (preg_match('/^[A-Za-z0-9_.]{2,64}$/', $value)) {
            return ['name' => $value];
        }

        return null;
    }

    private function isVkInvalidPath(string $name): bool
    {
        return str_starts_with($name, 'wall-')
            || in_array(strtolower($name), ['app', 'write'], true);
    }

    private function isVkCommunity(string $peer, string $raw = ''): bool
    {
        $peer = trim($peer);
        if (preg_match('/^(club|public|group)\d+$/i', $peer) === 1) {
            return true;
        }

        $path = $this->urlPath($raw !== '' ? $raw : 'https://vk.com/'.$peer);
        if ($path === null) {
            return false;
        }
        $segment = explode('/', trim($path, '/'))[0] ?? '';

        return preg_match('/^(club|public|group)\d+$/i', $segment) === 1;
    }

    private function urlPath(string $value): ?string
    {
        if (! preg_match('#^https?://#i', $value)) {
            if (preg_match('#^(t\.me|telegram\.me|vk\.com|vk\.ru|m\.vk\.com)/#i', $value)) {
                $value = 'https://'.$value;
            } else {
                return null;
            }
        }

        $path = parse_url($value, PHP_URL_PATH);

        return is_string($path) ? ltrim($path, '/') : null;
    }
}
