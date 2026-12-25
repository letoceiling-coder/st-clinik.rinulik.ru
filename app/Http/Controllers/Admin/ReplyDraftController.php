<?php

namespace App\Http\Controllers\Admin;

use App\Jobs\GenerateReplyDraftJob;
use App\Models\CampaignRecipient;
use App\Models\OutreachMessage;
use App\Models\OutreachReplyDraft;
use App\Services\Offers\MessengerOfferSender;
use App\Services\Offers\OutreachRateGuard;
use App\Services\Offers\ReplyAssistantSettings;
use App\Services\Offers\ReplyDraftService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/** Диалоги с клиниками: черновики ответов и контроль каналов рассылки. */
class ReplyDraftController extends AdminController
{
    /** @var array<string, string> */
    private const CHANNELS = ['telegram' => 'Telegram', 'whatsapp' => 'WhatsApp', 'max' => 'MAX', 'vk' => 'ВКонтакте'];

    public function index(MessengerOfferSender $messenger, OutreachRateGuard $rateGuard, ReplyAssistantSettings $settings): Response
    {
        $pending = OutreachReplyDraft::query()->where('status', OutreachReplyDraft::PENDING);
        $total = (clone $pending)->count();

        $drafts = $pending
            ->with(['campaignRecipient.clinic:id,name', 'inbound'])
            ->orderBy('id')
            ->limit(30)
            ->get();

        $history = OutreachMessage::query()
            ->whereIn('campaign_recipient_id', $drafts->pluck('campaign_recipient_id'))
            ->orderBy('id')
            ->get(['id', 'campaign_recipient_id', 'direction', 'text', 'created_at'])
            ->groupBy('campaign_recipient_id');

        $queued = CampaignRecipient::query()
            ->where('status', 'queued')
            ->whereHas('campaign', fn ($q) => $q->where('status', 'running'))
            ->selectRaw('channel, count(*) as total')
            ->groupBy('channel')
            ->pluck('total', 'channel');

        $limits = $rateGuard->status()['send'] ?? [];

        $channels = [];
        foreach (self::CHANNELS as $key => $label) {
            $channels[] = [
                'label' => $label,
                'connected' => $messenger->available($key),
                'used_today' => (int) ($limits[$key]['used_today'] ?? 0),
                'daily' => (int) ($limits[$key]['daily'] ?? 0),
                'queued' => (int) ($queued[$key] ?? 0),
            ];
        }

        return $this->render('Admin/Crm/Dialogs', 'Диалоги с клиниками', [
            'channels' => $channels,
            'total' => $total,
            'assistant' => $settings->get(),
            'dialogs' => $drafts->map(fn (OutreachReplyDraft $draft) => [
                'id' => $draft->id,
                'clinic_id' => $draft->campaignRecipient->clinic_id,
                'clinic' => $draft->campaignRecipient->clinic?->name ?? 'Клиника удалена',
                'channel' => self::CHANNELS[$draft->inbound?->channel] ?? (string) $draft->inbound?->channel,
                'draft' => (string) $draft->draft,
                'needs_human' => $draft->needs_human,
                'reason' => $draft->reason,
                'messages' => $history->get($draft->campaign_recipient_id, collect())
                    ->take(-8)
                    ->map(fn (OutreachMessage $m) => [
                        'id' => $m->id,
                        'incoming' => $m->direction === 'in',
                        'text' => (string) $m->text,
                        'at' => $m->created_at?->format('d.m H:i'),
                    ])
                    ->values(),
            ])->values(),
        ]);
    }

    public function settings(Request $request, ReplyAssistantSettings $settings): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'knowledge' => ['nullable', 'string', 'max:12000'],
        ]);

        $settings->save((bool) $data['enabled'], (string) ($data['knowledge'] ?? ''));

        return back()->with('success', 'Настройки ассистента сохранены.');
    }

    public function send(Request $request, OutreachReplyDraft $draft, ReplyDraftService $drafts): RedirectResponse
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:2000']]);

        $error = $drafts->send($draft, trim($data['text']), $request->user());

        return $error === null
            ? back()->with('success', 'Ответ отправлен.')
            : back()->with('warning', $error);
    }

    public function regenerate(OutreachReplyDraft $draft): RedirectResponse
    {
        abort_unless($draft->status === OutreachReplyDraft::PENDING, 409);
        GenerateReplyDraftJob::dispatch($draft->id);

        return back()->with('success', 'Готовим новый черновик, обновите страницу через минуту.');
    }

    public function dismiss(OutreachReplyDraft $draft): RedirectResponse
    {
        if ($draft->status === OutreachReplyDraft::PENDING) {
            $draft->update(['status' => OutreachReplyDraft::DISMISSED, 'handled_at' => now()]);
        }

        return back()->with('success', 'Диалог закрыт без ответа.');
    }
}
