<?php

/*
 * Реквизиты оператора персональных данных и версия документов.
 * Адрес, телефон и email по решению владельца не публикуются: обращения принимает форма /privacy-request.
 * Версию нужно менять при каждом изменении текста согласия или политики.
 */
return [
    'operator' => [
        'name' => env('LEGAL_OPERATOR_NAME', 'Индивидуальный предприниматель Пешков Илья Владимирович'),
        'inn' => env('LEGAL_OPERATOR_INN', '091230801861'),
        'ogrnip' => env('LEGAL_OPERATOR_OGRNIP', '323090000020721'),
        'address' => env('LEGAL_OPERATOR_ADDRESS', ''),
        'email' => env('LEGAL_OPERATOR_EMAIL', ''),
        'phone' => env('LEGAL_OPERATOR_PHONE', ''),
    ],
    // Закрытый ящик владельца: на него приходят тексты обращений. На сайте не показывается.
    'requests_email' => env('LEGAL_REQUESTS_EMAIL', ''),
    'consent_version' => '2026-12',
];
