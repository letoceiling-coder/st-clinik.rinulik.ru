<?php

/*
 * Режим «сайт в разработке»: посетители видят заглушку, полный сайт доступен только администраторам.
 * На боевом сервере включён по умолчанию. Открыть сайт: SITE_CLOSED=false в .env и config:cache.
 */
return [
    'closed' => env('SITE_CLOSED', env('APP_ENV', 'production') === 'production'),
];
