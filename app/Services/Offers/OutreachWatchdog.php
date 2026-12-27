<?php

namespace App\Services\Offers;

use App\Models\CampaignRecipient;
use App\Models\OutreachMessage;
use App\Models\OutreachReplyDraft;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Сторож рассылки: всё, что требует человека, уходит суперадминам в кабинет и в Telegram-бот
 * (уведомления кабинета бот дублирует сам).
 */
class OutreachWatchdog
{
    /** Сколько клиника может ждать ответа, прежде чем позвать человека. */
    private const ANSWER_MINUTES = 30;

    private const LOOK_BACK_DAYS = 14;

    private const STALL_HOURS = 3;

    private const FAILURES_PER_HOUR = 5;

    /** @var array<string, string> */
    private const CHANNELS = ['telegram' => 'Telegram', 'whatsapp' => 'WhatsApp', 'max' => 'MAX', 'vk' => 'ВКонтакте'];

    public function __construct(
        private readonly MessengerOfferSender $sender,
        private readonly OutreachRateGuard $rateGuard,
    ) {}

    /** @return int сколько сигналов отправлено */
    public function run(): int
    {
        $hour = (int) now('Europe/Moscow')->hour;
        // Ночью не будим: всё найденное уйдёт утром.
        if ($hour < 9 || $hour >= 21) {
            return 0;
        }

        return $this->unanswered() + $this->channels($hour) + $this->failures();
    }

    /** Клиники, чьё последнее сообщение осталось без ответа. */
    private function unanswered(): int
    {
        $latest = OutreachMessage::query()
            ->where('direction', 'in')
            ->where('is_test', false)
            ->whereNotNull('campaign_recipient_id')
            ->where(fn ($q) => $q->whereNull('kind')->orWhere('kind', '!=', 'auto_reply'))
            ->where('created_at', '>=', now()->subDays(self::LOOK_BACK_DAYS))
            ->with(['campaignRecipient.clinic:id,name,outreach_opt_out_at'])
            ->orderByDesc('id')
            ->get()
            ->unique('campaign_recipient_id')
            ->filter(function (OutreachMessage $message): bool {
                $recipient = $message->campaignRecipient;
                if ($recipient === null || $recipient->status === 'unsubscribed' || $recipient->clinic?->outreach_opt_out_at !== null
                    || $message->created_at->gt(now()->subMinutes(self::ANSWER_MINUTES))) {
                    return false;
                }
                // Сообщение о передаче специалисту — ещё не ответ.
                $answered = OutreachMessage::query()
                    ->where('campaign_recipient_id', $recipient->id)
                    ->where('direction', 'out')
                    ->where('id', '>', $message->id)
                    ->where(fn ($q) => $q->whereNull('kind')->orWhere('kind', '!=', ReplyDraftService::HANDOFF_KIND))
                    ->exists();

                return ! $answered && ! OutreachReplyDraft::query()
                    ->where('inbound_message_id', $message->id)
                    ->where('status', OutreachReplyDraft::DISMISSED)
                    ->exists();
            })
            // О каждом сообщении напоминаем не чаще раза в сутки.
            ->filter(fn (OutreachMessage $message): bool => Cache::add('outreach:watch:unanswered:'.$message->id, true, now()->addDay()))
            ->values();

        if ($latest->isEmpty()) {
            return 0;
        }

        $lines = $latest->take(10)->map(fn (OutreachMessage $m): string => '— '.($m->campaignRecipient?->clinic?->name ?? 'Клиника')
            .' ('.(self::CHANNELS[$m->channel] ?? $m->channel).', '.$m->created_at->format('d.m H:i').'): '
            .(Str::limit(trim((string) $m->text), 80, '…') ?: 'сообщение без текста'));
        if ($latest->count() > 10) {
            $lines->push('…и ещё '.($latest->count() - 10));
        }
        $this->notify('Клиники ждут ответа: '.$latest->count(), $lines->implode("\n"), route('crm.dialogs'));

        return 1;
    }

    /** Канал отключён или молчит, хотя в очереди есть сообщения. */
    private function channels(int $hour): int
    {
        $alerts = 0;
        foreach (self::CHANNELS as $channel => $label) {
            // Первые сообщения отключены, но ответы клиникам всё равно требуют подключённого аккаунта.
            if (in_array($channel, (array) config('outreach.paused_channels', []), true)) {
                if (! $this->sender->available($channel)) {
                    $alerts += $this->once("down:{$channel}", 24, "{$label}: канал отключён",
                        'Ответы клиникам не уходят. Подключите аккаунт в парсере.');
                }

                continue;
            }

            $due = CampaignRecipient::query()
                ->whereHas('campaign', fn ($q) => $q->where('status', 'running')->where('strategy', 'chain'))
                ->where('channel', $channel)
                ->where('status', 'queued')
                ->where(fn ($q) => $q->whereNull('available_at')->orWhere('available_at', '<=', now()))
                ->count();
            if ($due === 0) {
                continue;
            }

            if (! $this->sender->available($channel)) {
                $alerts += $this->once("down:{$channel}", self::STALL_HOURS, "{$label}: канал отключён",
                    "Сообщений в очереди: {$due}. Подключите аккаунт в парсере — отправка продолжится сама.");

                continue;
            }

            // Простой считаем только днём, когда отправка точно идёт, и не во время суточного лимита.
            if ($hour < 12 || $hour >= 18 || $this->rateGuard->wait('send', $channel) > 3600) {
                continue;
            }
            $last = CampaignRecipient::query()->where('channel', $channel)->max('sent_at');
            if ($last !== null && now()->parse($last)->lt(now()->subHours(self::STALL_HOURS))) {
                $alerts += $this->once("stall:{$channel}", self::STALL_HOURS, "{$label}: отправка стоит",
                    'Ничего не уходило с '.now()->parse($last)->format('d.m H:i').", в очереди: {$due}.");
            }
        }

        return $alerts;
    }

    /** Упавшие задачи ответов и всплеск ошибок отправки. */
    private function failures(): int
    {
        $alerts = 0;
        $jobs = DB::table('failed_jobs')
            ->where('failed_at', '>=', now()->subHour())
            ->where(fn ($q) => $q->where('payload', 'like', '%SendReplyVideoJob%')
                ->orWhere('payload', 'like', '%SendAutoReplyJob%')
                ->orWhere('payload', 'like', '%GenerateReplyDraftJob%'))
            ->count();
        if ($jobs > 0) {
            $alerts += $this->once('jobs', 1, 'Ответы клиникам не отправляются', "Упавших задач за час: {$jobs}. Проверьте диалоги.");
        }

        $failed = CampaignRecipient::query()->where('status', 'failed')->where('updated_at', '>=', now()->subHour())->count();
        if ($failed >= self::FAILURES_PER_HOUR) {
            $alerts += $this->once('failed', 1, 'Много ошибок отправки', "За час не отправлено сообщений: {$failed}. Причины видны в кампаниях.");
        }

        return $alerts;
    }

    private function once(string $key, int $hours, string $title, string $body): int
    {
        if (! Cache::add('outreach:watch:'.$key, true, now()->addHours($hours))) {
            return 0;
        }
        $this->notify($title, $body, route('admin.offers.index'));

        return 1;
    }

    private function notify(string $title, string $body, string $url): void
    {
        User::query()->where('role', 'superadmin')->where('status', 'active')->pluck('id')
            ->each(fn (int $id) => UserNotification::query()->create([
                'user_id' => $id,
                'type' => 'outreach_watch',
                'title' => $title,
                'body' => $body,
                'url' => $url,
            ]));
    }
}
