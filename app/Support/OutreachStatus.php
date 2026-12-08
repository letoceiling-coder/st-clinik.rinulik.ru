<?php

namespace App\Support;

final class OutreachStatus
{
    public const UNCHECKED = 'unchecked';

    public const NO_CONTACTS = 'no_contacts';

    public const READY = 'ready';

    public const QUEUED = 'queued';

    public const SENT = 'sent';

    public const DELIVERED = 'delivered';

    public const READ = 'read';

    public const NO_ANSWER = 'no_answer';

    public const REPLIED = 'replied';

    public const INTERESTED = 'interested';

    public const CONNECTED = 'connected';

    public const REFUSED = 'refused';

    public const DATA_DELETED = 'data_deleted';

    public const ERROR = 'error';

    /** @return array<string, string> */
    public static function labels(): array
    {
        return [
            self::UNCHECKED => 'Не проверена',
            self::NO_CONTACTS => 'Нет контактов',
            self::READY => 'Готова к отправке',
            self::QUEUED => 'В очереди',
            self::SENT => 'Отправлено',
            self::DELIVERED => 'Доставлено',
            self::READ => 'Прочитано',
            self::NO_ANSWER => 'Без ответа',
            self::REPLIED => 'Ответила',
            self::INTERESTED => 'Интерес',
            self::CONNECTED => 'Подключена',
            self::REFUSED => 'Отказ',
            self::DATA_DELETED => 'Данные удалены',
            self::ERROR => 'Ошибка',
        ];
    }

    /**
     * @return array<string, string> Badge tone или пустая строка для нейтрального
     */
    public static function tones(): array
    {
        return [
            self::UNCHECKED => '',
            self::NO_CONTACTS => 'dark',
            self::READY => 'info',
            self::QUEUED => 'info',
            self::SENT => 'primary',
            self::DELIVERED => 'primary',
            self::READ => 'primary',
            self::NO_ANSWER => 'warning',
            self::REPLIED => 'success',
            self::INTERESTED => 'success',
            self::CONNECTED => 'success',
            self::REFUSED => 'danger',
            self::DATA_DELETED => 'danger',
            self::ERROR => 'danger',
        ];
    }
}
