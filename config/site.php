<?php

/*
 * Режим «сайт в разработке»: посетители видят заглушку, полный сайт доступен только администраторам.
 * На боевом сервере включён по умолчанию. Открыть сайт: SITE_CLOSED=false в .env и config:cache.
 */
return [
    'closed' => env('SITE_CLOSED', env('APP_ENV', 'production') === 'production'),

    /*
     * Аккаунты, которым закрытый сайт открыт целиком, как администраторам: тестовые кабинеты клиник.
     * Список через запятую в SITE_PREVIEW_EMAILS; тестовый кабинет удаляется вместе с записью отсюда.
     */
    'preview_emails' => array_values(array_filter(array_map(
        fn (string $email): string => strtolower(trim($email)),
        explode(',', (string) env('SITE_PREVIEW_EMAILS', 'dsc-24@yandex.ru')),
    ))),
];
