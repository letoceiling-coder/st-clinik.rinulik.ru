<?php

namespace App\Http\Controllers\Admin;

use App\Models\TelegramBotAdmin;
use App\Services\Audit;
use App\Services\Telegram\TelegramBotClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Inertia\Response;
use Throwable;

class TelegramBotController extends AdminController
{
    public function index(Request $request, TelegramBotClient $client): Response
    {
        $this->superadminOnly($request);

        return $this->render('Admin/TelegramBot', 'Бот уведомлений', [
            'configured' => $client->configured(),
            'bot_username' => (string) config('services.telegram_bot.username'),
            'requests' => TelegramBotAdmin::query()->with('decider:id,name')->latest('requested_at')->limit(100)->get()
                ->map(fn (TelegramBotAdmin $row) => [
                    'id' => $row->id,
                    'name' => $row->name,
                    'username' => $row->username,
                    'status' => $row->status,
                    'requested_at' => $row->requested_at->format('d.m.Y H:i'),
                    'decided_at' => $row->decided_at?->format('d.m.Y H:i'),
                    'decided_by' => $row->decider?->name,
                ])->all(),
        ]);
    }

    public function decide(Request $request, TelegramBotAdmin $telegramBotAdmin, TelegramBotClient $client): RedirectResponse
    {
        $this->superadminOnly($request);
        $status = $request->validate(['status' => ['required', Rule::in([
            TelegramBotAdmin::APPROVED, TelegramBotAdmin::REJECTED, TelegramBotAdmin::REVOKED,
        ])]])['status'];

        // Одобрить или отклонить можно только новую заявку, отозвать — только выданный доступ.
        $expected = $status === TelegramBotAdmin::REVOKED ? TelegramBotAdmin::APPROVED : TelegramBotAdmin::PENDING;
        abort_unless($telegramBotAdmin->status === $expected, 422);

        $telegramBotAdmin->update(['status' => $status, 'decided_by' => $request->user()->id, 'decided_at' => now()]);
        Audit::log("telegram_bot.{$status}", $telegramBotAdmin);

        $text = match ($status) {
            TelegramBotAdmin::APPROVED => "Доступ одобрен. Сюда будут приходить уведомления.\n/links — ссылка подключения мессенджеров\n/status — состояние каналов\n/test — проверить путь клиента",
            TelegramBotAdmin::REJECTED => 'Заявка отклонена.',
            default => 'Доступ к уведомлениям отозван.',
        };
        try {
            $client->send($telegramBotAdmin->chat_id, $text);
        } catch (Throwable $e) {
            Log::warning('telegram_bot.decision_send_failed', ['error' => $e->getMessage()]);
        }

        return back()->with('success', 'Решение сохранено.');
    }

    private function superadminOnly(Request $request): void
    {
        abort_unless($request->user()?->role === 'superadmin', 403);
    }
}
