<?php

return [
    'limits' => [
        'telegram' => 4096,
        'telegram_caption' => 1024,
        'vk' => 4096,
        'max' => 4000,
        'email_subject_recommended' => 60,
        'email_preheader' => 100,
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
    'recheck_days' => 30,
    'rate_limits' => [
        'send' => [
            'telegram' => ['min_interval' => 30, 'daily' => 40],
            'max' => ['min_interval' => 30, 'daily' => 30],
            'vk' => ['min_interval' => 45, 'daily' => 20],
            'email' => ['min_interval' => 0, 'daily' => 300],
        ],
        'phone_check' => [
            'telegram' => ['min_interval' => 10, 'daily' => 100],
            'max' => ['min_interval' => 5, 'daily' => 200],
        ],
    ],
];
