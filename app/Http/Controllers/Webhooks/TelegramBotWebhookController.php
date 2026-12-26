<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Services\Telegram\TelegramBotConversation;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class TelegramBotWebhookController extends Controller
{
    public function __invoke(Request $request, TelegramBotConversation $conversation): Response
    {
        // Без секрета вебхук закрыт: иначе любой мог бы выдать себя за одобренного администратора.
        $secret = (string) config('services.telegram_bot.webhook_secret');
        abort_if($secret === '', 403);
        abort_unless(hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token')), 403);

        $conversation->handle($request->all());

        return response('ok', 200);
    }
}
