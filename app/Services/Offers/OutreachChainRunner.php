<?php

namespace App\Services\Offers;

use App\Exceptions\MessengerDeferredException;
use App\Exceptions\OutreachBlockedException;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Clinic;
use App\Models\StopListEntry;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class OutreachChainRunner
{
    private const SPACING_CACHE_KEY = 'outreach:chain:next_send_at';

    private const LONG_WAIT_SECONDS = 900;

    private const PAUSED_REASON = 'Первые сообщения в этом канале отключены';

    public function __construct(
        private readonly CampaignService $campaigns,
        private readonly MessengerOfferSender $messenger,
        private readonly OutreachRateGuard $rateGuard,
        private readonly OfferSettings $settings,
        private readonly OutreachGate $gate,
        private readonly ClinicOutreachStatusResolver $outreachStatus,
    ) {}

    /**
     * @return array{sent: int, reason: string|null}
     */
    public function runOnce(): array
    {
        $this->stopAnsweredChains();
        $this->passPausedSteps();
        $sent = $this->deliverDueEmails();
        if ($sent >= 20) {
            return ['sent' => $sent, 'reason' => null];
        }

        $spacing = $this->spacingWaitSeconds();
        if ($spacing > 0) {
            return ['sent' => $sent, 'reason' => 'spacing'];
        }

        $chain = config('outreach.chain', []);
        $fromHour = (int) ($chain['from_hour'] ?? 10);
        $toHour = (int) ($chain['to_hour'] ?? 18);

        $candidates = CampaignRecipient::query()
            ->whereHas('campaign', fn ($q) => $q->where('status', 'running')->where('strategy', 'chain'))
            ->where('status', 'queued')
            ->whereNotIn('channel', [...Campaign::AUTO_CHANNELS, ...$this->pausedChannels()])
            ->where(function ($q): void {
                $q->whereNull('available_at')->orWhere('available_at', '<=', now());
            })
            ->with(['campaign', 'offer', 'clinic.city.regionModel'])
            ->orderBy('available_at')
            ->orderBy('id')
            ->limit(200)
            ->get();

        $windowBlock = true;
        $limitsBlock = true;
        $gateBlock = true;
        $deferred = [];

        foreach ($candidates as $recipient) {
            if (isset($deferred[$recipient->channel])) {
                continue;
            }

            $clinic = $recipient->clinic;
            if ($clinic === null) {
                continue;
            }

            $local = now($clinic->outreachTimezone());
            $hour = (int) $local->hour;
            if ($hour < $fromHour || $hour >= $toHour) {
                continue;
            }
            $windowBlock = false;

            // В тестовом режиме шаги не из списка не трогаем: они дождутся боевого режима.
            if (! $this->gate->allows($recipient->channel, (string) $recipient->contact)) {
                continue;
            }
            $gateBlock = false;

            $wait = $this->rateGuard->wait('send', $recipient->channel);
            if ($wait > 0) {
                // Долгое ожидание (суточный лимит): убираем канал из начала выборки, чтобы не задерживать другие.
                if ($wait > self::LONG_WAIT_SECONDS) {
                    $this->postponeChannel($recipient->channel, now()->addSeconds($wait));
                    $deferred[$recipient->channel] = true;
                }

                continue;
            }
            $limitsBlock = false;

            $stop = $this->chainStopReason($recipient->campaign, $clinic);
            if ($stop !== null) {
                $this->skipClinicPending($recipient->campaign_id, $clinic->id, $stop);

                continue;
            }

            try {
                return $this->sendMessengerStep($recipient, $sent);
            } catch (MessengerDeferredException $e) {
                $this->deferChannel($recipient, $e);
                $deferred[$recipient->channel] = true;
            }
        }

        $this->completeFinishedCampaigns();

        $reason = match (true) {
            $candidates->isEmpty() => null,
            $windowBlock => 'window',
            $gateBlock => 'gate',
            $limitsBlock => 'limits',
            default => null,
        };

        return ['sent' => $sent, 'reason' => $reason];
    }

    /**
     * Шаг в отключённом канале уступает очередь следующему каналу клиники. Если другого канала нет,
     * шаг остаётся в очереди и уйдёт, когда канал снова включат.
     */
    private function passPausedSteps(): void
    {
        $paused = $this->pausedChannels();
        if ($paused === []) {
            return;
        }

        $rows = CampaignRecipient::query()
            ->whereHas('campaign', fn ($q) => $q->where('status', 'running')->where('strategy', 'chain'))
            ->where('status', 'queued')
            ->whereIn('channel', $paused)
            ->whereExists(function ($q) use ($paused): void {
                $q->selectRaw('1')->from('campaign_recipients as later')
                    ->whereColumn('later.campaign_id', 'campaign_recipients.campaign_id')
                    ->whereColumn('later.clinic_id', 'campaign_recipients.clinic_id')
                    ->where('later.status', 'waiting')
                    ->whereNotIn('later.channel', $paused);
            })
            ->with('clinic')
            ->orderBy('id')
            ->limit(200)
            ->get();

        $delayHours = (int) config('outreach.chain.step_delay_hours', 72);
        foreach ($rows as $row) {
            $row->update(['status' => 'skipped', 'error' => self::PAUSED_REASON]);
            $chain = CampaignRecipient::query()
                ->where('campaign_id', $row->campaign_id)
                ->where('clinic_id', $row->clinic_id)
                ->whereNotNull('chain_position');
            // Если клинике уже писали в другой канал, пауза между шагами сохраняется.
            $lastSent = (clone $chain)->whereNotNull('sent_at')->latest('sent_at')->first()?->sent_at;
            $next = $chain->where('status', 'waiting')->whereNotIn('channel', $paused)->orderBy('chain_position')->first();
            $next?->update([
                'status' => 'queued',
                'available_at' => $lastSent === null ? now() : now()->max($lastSent->copy()->addHours($delayHours)),
            ]);
            if ($row->clinic !== null) {
                $this->outreachStatus->refresh($row->clinic);
            }
        }
    }

    /** @return list<string> */
    private function pausedChannels(): array
    {
        return array_values((array) config('outreach.paused_channels', []));
    }

    private function deliverDueEmails(): int
    {
        $rules = $this->settings->rules();
        $chain = config('outreach.chain', []);
        $fromHour = (int) ($chain['from_hour'] ?? 10);
        $toHour = (int) ($chain['to_hour'] ?? 18);
        $dailyLeft = max(0, (int) $rules['daily_email'] - $this->emailsSentToday());
        if ($dailyLeft <= 0) {
            return 0;
        }

        $sent = 0;
        $queue = CampaignRecipient::query()
            ->whereHas('campaign', fn ($q) => $q->where('status', 'running')->where('strategy', 'chain'))
            ->where('channel', 'email')
            ->where('status', 'queued')
            ->with(['campaign', 'clinic.city.regionModel'])
            ->orderBy('id')
            ->limit(min(20, $dailyLeft))
            ->get();

        foreach ($queue as $recipient) {
            if ($sent >= 20 || $sent >= $dailyLeft) {
                break;
            }
            $clinic = $recipient->clinic;
            if ($clinic === null) {
                continue;
            }
            $local = now($clinic->outreachTimezone());
            $hour = (int) $local->hour;
            if ($hour < $fromHour || $hour >= $toHour) {
                continue;
            }
            if (! $this->gate->allows('email', (string) $recipient->contact)) {
                continue;
            }
            $stop = $this->chainStopReason($recipient->campaign, $clinic);
            if ($stop !== null) {
                $this->skipClinicPending($recipient->campaign_id, $clinic->id, $stop);

                continue;
            }
            $this->campaigns->deliver($recipient);
            $sent++;
        }

        return $sent;
    }

    /**
     * @return array{sent: int, reason: string|null}
     */
    private function sendMessengerStep(CampaignRecipient $recipient, int $alreadySent): array
    {
        try {
            $this->messenger->send($recipient, null);
            $recipient->refresh();
            $recipient->forceFill(['error' => null, 'attempts' => $recipient->attempts + 1]);
            $recipient->advance('sent');
            $offer = $recipient->offer;
            if ($offer !== null && $offer->status === 'ready') {
                $offer->update(['status' => 'sent']);
            }
            $this->activateNextStep($recipient, false);
            $this->setSpacing();
            $this->completeFinishedCampaigns();

            return ['sent' => $alreadySent + 1, 'reason' => null];
        } catch (MessengerDeferredException $e) {
            throw $e;
        } catch (OutreachBlockedException $e) {
            $recipient->update([
                'status' => 'skipped',
                'error' => mb_substr($e->getMessage(), 0, 250),
            ]);
            $this->completeFinishedCampaigns();

            return ['sent' => $alreadySent, 'reason' => 'blocked'];
        } catch (\Throwable $e) {
            $hitNetwork = $this->messengerAttemptedNetwork($e);
            $message = mb_strtolower($e->getMessage());
            $attempts = $recipient->attempts + 1;
            $unusable = $this->isUnusableContact($message);
            if ($unusable || $attempts >= 3) {
                $recipient->update([
                    'attempts' => $attempts,
                    'error' => mb_substr($e->getMessage(), 0, 250),
                    'status' => 'failed',
                ]);
                $this->activateNextStep($recipient, true);
            } else {
                $recipient->update([
                    'attempts' => $attempts,
                    'error' => mb_substr($e->getMessage(), 0, 250),
                    'status' => 'queued',
                    'available_at' => now()->addMinutes(10),
                ]);
            }
            if ($hitNetwork) {
                $this->setSpacing();
            }
            $this->completeFinishedCampaigns();

            return ['sent' => $alreadySent, 'reason' => null];
        }
    }

    /**
     * Откладывает всю очередь канала, не тратя попытки: иначе она расходуется впустую
     * и занимает начало выборки, задерживая другие каналы.
     */
    private function deferChannel(CampaignRecipient $recipient, MessengerDeferredException $e): void
    {
        $recipient->update(['error' => mb_substr($e->getMessage(), 0, 250)]);
        $this->postponeChannel($recipient->channel, now()->addSeconds($e->retryAfter));

        // Запрос к парсеру был — выдерживаем обычную паузу между сообщениями.
        if ($e->getPrevious() !== null) {
            $this->setSpacing();
        }
    }

    private function postponeChannel(string $channel, Carbon $until): void
    {
        CampaignRecipient::query()
            ->whereHas('campaign', fn ($q) => $q->where('status', 'running')->where('strategy', 'chain'))
            ->where('channel', $channel)
            ->where('status', 'queued')
            ->where(fn ($q) => $q->whereNull('available_at')->orWhere('available_at', '<', $until))
            ->update(['available_at' => $until]);
    }

    private function messengerAttemptedNetwork(\Throwable $e): bool
    {
        if ($e->getPrevious() instanceof ConnectionException) {
            return true;
        }
        if ($e instanceof RuntimeException) {
            $msg = $e->getMessage();
            if (str_contains($msg, 'Парсер недоступен') || str_contains($msg, 'NOT_ON_WHATSAPP')) {
                return true;
            }
            if ($msg === 'КП не найдено.') {
                return false;
            }

            return $e->getPrevious() !== null;
        }

        return true;
    }

    private function isUnusableContact(string $messageLower): bool
    {
        foreach (['not_on_whatsapp', 'не найден', 'не зарегистрирован', 'личные сообщения', 'private'] as $needle) {
            if (str_contains($messageLower, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function activateNextStep(CampaignRecipient $current, bool $immediate): void
    {
        $delayHours = (int) config('outreach.chain.step_delay_hours', 72);
        $next = CampaignRecipient::query()
            ->where('campaign_id', $current->campaign_id)
            ->where('clinic_id', $current->clinic_id)
            ->where('status', 'waiting')
            ->orderBy('chain_position')
            ->first();
        if ($next === null) {
            return;
        }
        $next->update([
            'status' => 'queued',
            'available_at' => $immediate ? now() : now()->addHours($delayHours),
        ]);
    }

    private function chainStopReason(Campaign $campaign, Clinic $clinic): ?string
    {
        $clinic->loadMissing('organization');
        if ($clinic->outreach_opt_out_at !== null) {
            return 'клиника отказалась от рассылки';
        }
        if (! $clinic->isOwnerless()) {
            return 'клиника получила владельца';
        }

        $rows = CampaignRecipient::query()
            ->where('campaign_id', $campaign->id)
            ->where('clinic_id', $clinic->id)
            ->get(['status', 'contact', 'channel', 'chat_replied_at', 'clicked_at', 'replied_at', 'connected_at', 'unsubscribed_at']);

        foreach ($rows as $row) {
            if ($row->status === 'unsubscribed') {
                return 'отписка';
            }
            if ($row->chat_replied_at !== null || $row->clicked_at !== null || $row->replied_at !== null
                || $row->connected_at !== null || $row->unsubscribed_at !== null) {
                return 'есть отклик';
            }
            if (filled($row->contact) && StopListEntry::blocks($row->channel, $row->contact)) {
                return 'контакт в стоп-листе';
            }
        }

        return null;
    }

    /** Останавливает цепочки клиник, которые уже ответили, перешли по ссылке или отписались. */
    private function stopAnsweredChains(): void
    {
        $answered = CampaignRecipient::query()
            ->whereHas('campaign', fn ($q) => $q->where('status', 'running')->where('strategy', 'chain'))
            ->where(function ($q): void {
                $q->whereNotNull('chat_replied_at')
                    ->orWhereNotNull('clicked_at')
                    ->orWhereNotNull('replied_at')
                    ->orWhereNotNull('connected_at')
                    ->orWhereNotNull('unsubscribed_at')
                    ->orWhere('status', 'unsubscribed');
            })
            ->whereExists(function ($q): void {
                $q->selectRaw('1')->from('campaign_recipients as pending')
                    ->whereColumn('pending.campaign_id', 'campaign_recipients.campaign_id')
                    ->whereColumn('pending.clinic_id', 'campaign_recipients.clinic_id')
                    ->whereIn('pending.status', ['queued', 'waiting']);
            })
            ->get(['campaign_id', 'clinic_id'])
            ->unique(fn (CampaignRecipient $r) => $r->campaign_id.'|'.$r->clinic_id);

        foreach ($answered as $row) {
            $this->skipClinicPending((int) $row->campaign_id, (int) $row->clinic_id, 'есть отклик');
        }
    }

    private function skipClinicPending(int $campaignId, int $clinicId, string $reason): void
    {
        CampaignRecipient::query()
            ->where('campaign_id', $campaignId)
            ->where('clinic_id', $clinicId)
            ->whereIn('status', ['queued', 'waiting'])
            ->update([
                'status' => 'skipped',
                'error' => 'Цепочка остановлена: '.$reason,
            ]);

        $clinic = Clinic::query()->find($clinicId);
        if ($clinic !== null) {
            $this->outreachStatus->refresh($clinic);
        }
    }

    private function completeFinishedCampaigns(): void
    {
        Campaign::query()
            ->where('status', 'running')
            ->where('strategy', 'chain')
            ->each(function (Campaign $campaign): void {
                $pending = $campaign->recipients()
                    ->whereIn('status', ['queued', 'waiting'])
                    ->exists();
                if (! $pending) {
                    $campaign->update(['status' => 'completed', 'completed_at' => now()]);
                }
            });
    }

    private function spacingWaitSeconds(): int
    {
        $until = Cache::get(self::SPACING_CACHE_KEY);
        if (! is_string($until)) {
            return 0;
        }
        $at = Carbon::parse($until);
        if ($at->isFuture()) {
            return (int) now()->diffInSeconds($at);
        }

        return 0;
    }

    public function spacingUntil(): ?Carbon
    {
        $until = Cache::get(self::SPACING_CACHE_KEY);
        if (! is_string($until)) {
            return null;
        }
        $at = Carbon::parse($until);

        return $at->isFuture() ? $at : null;
    }

    private function setSpacing(): void
    {
        $min = (int) config('outreach.chain.spacing_min', 30);
        $max = (int) config('outreach.chain.spacing_max', 60);
        $seconds = random_int(min($min, $max), max($min, $max));
        Cache::put(self::SPACING_CACHE_KEY, now()->addSeconds($seconds)->toIso8601String(), $seconds + 120);
    }

    private function emailsSentToday(): int
    {
        return CampaignRecipient::query()->where('channel', 'email')
            ->where('sent_at', '>=', now(CampaignService::TIMEZONE)->startOfDay()->utc())
            ->count();
    }
}
