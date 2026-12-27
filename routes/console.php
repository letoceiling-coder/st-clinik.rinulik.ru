<?php

use App\Services\System\SystemHealth;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('db:backup')->dailyAt('03:30')->withoutOverlapping()->onOneServer();
Schedule::command('queue:prune-failed --hours=720')->daily();
Schedule::command('parser:poll-tasks')->everyFifteenSeconds()->withoutOverlapping()->onOneServer();
Schedule::command('parser:poll-messenger-events')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('notifications:appointment-reminders')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('notifications:review-requests')->hourly()->withoutOverlapping()->onOneServer();
Schedule::command('assistant:reindex-catalog')->dailyAt('04:15')->withoutOverlapping()->onOneServer();
Schedule::command('broadcasts:dispatch-scheduled')->everyMinute()->withoutOverlapping()->onOneServer();
// Пульс планировщика и проверка состояния системы: о сбоях суперадмины узнают в MAX и на почте.
Schedule::call(fn () => Cache::forever(SystemHealth::SCHEDULER_BEAT_KEY, now()->toIso8601String()))->everyMinute()->name('health-heartbeat')->onOneServer();
Schedule::command('system:health-check')->everyTenMinutes()->withoutOverlapping()->onOneServer();
// Смена домена или токена: webhook бота MAX переустанавливается сам (без изменений запросов к MAX нет).
Schedule::command('max:sync-webhook')->hourly()->withoutOverlapping()->onOneServer();
Schedule::command('subscriptions:process')->dailyAt('09:00')->withoutOverlapping()->onOneServer();
Schedule::command('outreach:process-deletions')->dailyAt('04:40')->withoutOverlapping()->onOneServer();
Schedule::command('outreach:run-chains')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('outreach:watch')->everyTenMinutes()->withoutOverlapping()->onOneServer();
// Проверка мобильных номеров клиник в мессенджерах: у каждого канала свой процесс и свой темп (MAX — 30–40 с на номер).
foreach ((array) config('outreach.presence_sweep.channels') as $presenceChannel) {
    Schedule::command("outreach:presence-sweep {$presenceChannel} --minutes=9")->everyTenMinutes()->withoutOverlapping(30)->runInBackground()->onOneServer();
}
Schedule::command('outreach:refresh-statuses --only-active')->hourly()->withoutOverlapping()->onOneServer();
Schedule::command('privacy:purge')->dailyAt('04:50')->withoutOverlapping()->onOneServer();
