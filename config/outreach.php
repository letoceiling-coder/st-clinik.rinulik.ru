<?php

return [
    'chain' => [
        'from_hour' => 10,
        'to_hour' => 18,
        'step_delay_hours' => 72,
        'spacing_min' => 30,
        'spacing_max' => 60,
        'priority' => ['telegram', 'whatsapp', 'max', 'vk'],
    ],
    // Каналы, куда первые сообщения не отправляются; ответы клиникам идут как обычно.
    // WhatsApp отвязывает устройство прямо во время рассылки незнакомым номерам.
    'paused_channels' => array_values(array_filter(array_map('trim', explode(',', (string) env('OUTREACH_PAUSED_CHANNELS', 'whatsapp'))))),
    // Первое сообщение в мессенджере уходит без ссылок; страница КП, ссылка отказа и ролик — после ответа клиники.
    'link_after_reply' => (bool) env('OUTREACH_LINK_AFTER_REPLY', true),
    // Короткий ролик со ссылкой на страницу КП после первого ответа клиники в мессенджере (один раз на клинику).
    'reply_video' => [
        'enabled' => (bool) env('OUTREACH_REPLY_VIDEO', true),
        'path' => '/media/offer/short-vertical.mp4',
        'from_hour' => 9,
        'to_hour' => 20,
        'delay_min' => 20,
        'delay_max' => 60,
        'text' => "Спасибо! Страница «{org.name}»: {offer_link}\nВ видео — как пациенты записываются и как приходят заявки. Подтвердить страницу можно бесплатно прямо по ссылке.\nОтветы на частые вопросы: {faq_link}\nЕсли неактуально, страницу можно убрать из каталога: {stop_link}",
    ],
    'limits' => [
        'telegram' => 4096,
        'telegram_caption' => 1024,
        'vk' => 4096,
        'max' => 4000,
        'whatsapp' => 4096,
        'email_subject_recommended' => 60,
        'email_preheader' => 150,
        'email_html_kb' => 90,
    ],
    'service_contacts' => [
        'telegram' => [
            'mapsyandex',
            'yandex',
            'yandexmaps',
            'yandex_maps',
            'ya_maps',
            'yandexgo',
            'twogis',
            '2gis',
            'dvagis',
            'zoon',
            'zoonru',
            'prodoctorov',
            'napopravku',
            'sberzdorovie',
            'docdoc',
            'yandexmed',
            'yandex_health',
        ],
        'vk' => [
            'yandex.maps',
            'yandex',
            'yandexmaps',
            '2gis',
            'zoon',
            'prodoctorov',
            'napopravku',
            'sberzdorovie',
            'docdoc',
        ],
        'email' => [
            'domains' => [
                'yandex-team.ru',
                '2gis.ru',
                'zoon.ru',
                'prodoctorov.ru',
                'napopravku.ru',
            ],
            'local_parts' => [
                'noreply',
                'no-reply',
                'donotreply',
                'mailer-daemon',
            ],
        ],
    ],
    'opt_out_line' => 'Если неактуально — просто оставьте это сообщение без ответа. Убрать страницу клиники из каталога: {stop_link}',
    'deletion_grace_days' => 3,
    'recheck_days' => 30,
    // Фоновая проверка всех мобильных номеров клиник: каждый канал идёт своим темпом, только в эти часы (МСК).
    'presence_sweep' => [
        'enabled' => (bool) env('OUTREACH_PRESENCE_SWEEP', true),
        'hours' => [9, 21],
        // WhatsApp не проверяется фоном: массовые запросы номеров приводят к отвязке устройства.
        'channels' => ['max', 'telegram'],
    ],
    'metric_min' => [
        'views_30d' => 30,
        'city_views_30d' => 200,
        'city_leads_30d' => 10,
    ],
    'rate_limits' => [
        'send' => [
            // reply_reserve — ответы клиникам не должны ждать завтра, когда рассылка выбрала дневной лимит.
            'telegram' => ['min_interval' => 30, 'daily' => 40, 'reply_reserve' => 10, 'reply_interval' => 30],
            // Лимит парсера для MAX и WhatsApp — 60 в сутки: 50 на рассылку и 10 запаса на ответы клиникам.
            'max' => ['min_interval' => 30, 'daily' => 50, 'reply_reserve' => 10],
            'vk' => ['min_interval' => 45, 'daily' => 20],
            // WhatsApp выкидывает из сессии при частой отправке, поэтому пауза случайная и длинная.
            // reply_reserve — сверх daily только для ответов клиникам, рассылка этот запас не расходует.
            'whatsapp' => ['min_interval' => 240, 'max_interval' => 600, 'daily' => 50, 'reply_reserve' => 10, 'reply_interval' => 30],
            'email' => ['min_interval' => 0, 'daily' => 300],
        ],
        // Проверка «есть ли номер в мессенджере». Пауза случайная, от min_interval до max_interval секунд.
        // MAX: 30–40 с. Telegram ограничивает поиск по номерам (FLOOD_WAIT) — темп осторожный, дневной потолок.
        // WhatsApp: явного лимита нет, но массовые проверки — повод для бана профиля.
        'phone_check' => [
            'telegram' => ['min_interval' => 25, 'max_interval' => 40, 'daily' => 250],
            'max' => ['min_interval' => 30, 'max_interval' => 40, 'daily' => 1500],
            'whatsapp' => ['min_interval' => 60, 'max_interval' => 120, 'daily' => 200],
        ],
    ],
];
