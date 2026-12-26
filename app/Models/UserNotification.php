<?php

namespace App\Models;

use App\Jobs\ForwardToTelegramBotJob;
use App\Services\Telegram\TelegramBotNotifier;
use Illuminate\Database\Eloquent\Model;

class UserNotification extends Model
{
    protected $guarded = [];

    protected static function booted(): void
    {
        // Всё, что получает суперадмин в кабинете, дублируется в бот (заявка на сам бот — тоже).
        static::created(function (UserNotification $notification): void {
            if (! app(TelegramBotNotifier::class)->enabled()
                || ! User::query()->whereKey($notification->user_id)->where('role', 'superadmin')->exists()) {
                return;
            }

            ForwardToTelegramBotJob::dispatch((string) $notification->title, (string) $notification->body, $notification->url)->afterCommit();
        });
    }

    protected function casts(): array
    {
        return ['read_at' => 'datetime'];
    }
}
