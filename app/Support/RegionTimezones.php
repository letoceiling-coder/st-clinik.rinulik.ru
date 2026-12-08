<?php

namespace App\Support;

/**
 * Часовые пояса субъектов РФ для окна отправки КП по местному времени.
 * Регионы, которых нет в списке, живут по Москве.
 */
final class RegionTimezones
{
    public const DEFAULT = 'Europe/Moscow';

    /** @var array<string, string> */
    private const MAP = [
        'Калининградская область' => 'Europe/Kaliningrad',
        'Самарская область' => 'Europe/Samara',
        'Удмуртская Республика' => 'Europe/Samara',
        'Ульяновская область' => 'Europe/Ulyanovsk',
        'Астраханская область' => 'Europe/Astrakhan',
        'Саратовская область' => 'Europe/Saratov',
        'Республика Башкортостан' => 'Asia/Yekaterinburg',
        'Курганская область' => 'Asia/Yekaterinburg',
        'Оренбургская область' => 'Asia/Yekaterinburg',
        'Пермский край' => 'Asia/Yekaterinburg',
        'Свердловская область' => 'Asia/Yekaterinburg',
        'Тюменская область' => 'Asia/Yekaterinburg',
        'Челябинская область' => 'Asia/Yekaterinburg',
        'Ханты-Мансийский автономный округ — Югра' => 'Asia/Yekaterinburg',
        'Ямало-Ненецкий автономный округ' => 'Asia/Yekaterinburg',
        'Омская область' => 'Asia/Omsk',
        'Новосибирская область' => 'Asia/Novosibirsk',
        'Алтайский край' => 'Asia/Barnaul',
        'Республика Алтай' => 'Asia/Barnaul',
        'Томская область' => 'Asia/Tomsk',
        'Кемеровская область' => 'Asia/Novokuznetsk',
        'Красноярский край' => 'Asia/Krasnoyarsk',
        'Республика Тыва' => 'Asia/Krasnoyarsk',
        'Республика Хакасия' => 'Asia/Krasnoyarsk',
        'Иркутская область' => 'Asia/Irkutsk',
        'Республика Бурятия' => 'Asia/Irkutsk',
        'Забайкальский край' => 'Asia/Chita',
        'Амурская область' => 'Asia/Yakutsk',
        'Республика Саха (Якутия)' => 'Asia/Yakutsk',
        'Приморский край' => 'Asia/Vladivostok',
        'Хабаровский край' => 'Asia/Vladivostok',
        'Еврейская автономная область' => 'Asia/Vladivostok',
        'Магаданская область' => 'Asia/Magadan',
        'Сахалинская область' => 'Asia/Sakhalin',
        'Камчатский край' => 'Asia/Kamchatka',
        'Чукотский автономный округ' => 'Asia/Anadyr',
    ];

    public static function forRegionName(?string $name): string
    {
        if ($name === null) {
            return self::DEFAULT;
        }

        return self::MAP[trim($name)] ?? self::DEFAULT;
    }
}
