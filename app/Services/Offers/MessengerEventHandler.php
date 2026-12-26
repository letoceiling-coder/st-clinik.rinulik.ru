<?php

namespace App\Services\Offers;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Clinic;
use App\Models\OutreachMessage;
use App\Models\OutreachReplyDraft;
use App\Models\ParserEvent;
use App\Models\StopListEntry;
use App\Models\User;
use App\Models\UserNotification;
use App\Notifications\SystemAlertNotification;
use App\Support\ClinicAutoReply;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

class MessengerEventHandler
{
    private const OK_STATUSES = ['authorized', 'connected', 'online'];

    public function __construct(
        private readonly OfferSettings $settings,
        private readonly OptOutService $optOut,
        private readonly ReplyVideoSender $replyVideo,
        private readonly ReplyDraftService $replyDrafts,
    ) {}

    public function handle(ParserEvent $event): void
    {
        if ($event->processed_at !== null) {
            return;
        }

        try {
            $type = (string) ($event->payload['type'] ?? $event->type);
            $data = (array) ($event->payload['data'] ?? []);

            if (str_ends_with($type, '.reply') || str_ends_with($type, '.received')) {
                $this->handleInbound($type, $data);
            } elseif (str_ends_with($type, '.delivered')) {
                $this->handleDelivered($data);
            } elseif (str_ends_with($type, '.read')) {
                $this->handleRead($data);
            } elseif (in_array($type, ['account.status', 'vk.profile.status', 'max.profile.status', 'whatsapp.profile.status'], true)) {
                $this->handleAccountStatus($type, $data);
            }

            $event->update(['processed_at' => now(), 'error' => null]);
        } catch (Throwable $e) {
            $event->update(['error' => mb_substr($e->getMessage(), 0, 1000)]);
            throw $e;
        }
    }

    /** @param  array<string, mixed>  $data */
    private function handleInbound(string $type, array $data): void
    {
        $message = (array) ($data['message'] ?? []);
        if (($message['outgoing'] ?? false) === true) {
            return;
        }

        $channel = $this->channelFromType($type);
        if ($channel === null) {
            return;
        }

        $text = (string) ($message['text'] ?? '');
        $chatId = $this->chatIdFromInbound($type, $channel, $data, $message);
        $messageId = (string) ($message['id'] ?? '');

        $store = fn () => $this->storeInbound($type, $channel, $data, $message, $text, $chatId, $messageId);
        if ($messageId === '') {
            $store();

            return;
        }

        // Одно сообщение приходит несколькими событиями (.received и .reply, webhook и опрос) — под замком, по очереди.
        Cache::lock("parser:inbound:{$channel}:{$chatId}:{$messageId}", 60)->block(10, function () use ($store, $channel, $chatId, $messageId): void {
            $known = OutreachMessage::query()
                ->where('direction', 'in')
                ->where('channel', $channel)
                ->where('message_id', $messageId)
                ->when($chatId !== '', fn ($q) => $q->where('chat_id', $chatId))
                ->exists();
            if (! $known) {
                $store();
            }
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $message
     */
    private function storeInbound(string $type, string $channel, array $data, array $message, string $text, string $chatId, string $messageId): void
    {
        $testOutbound = $this->resolveTestOutbound($data);
        if ($testOutbound !== null) {
            OutreachMessage::query()->create([
                'offer_id' => $testOutbound->offer_id,
                'clinic_id' => $testOutbound->clinic_id,
                'channel' => $channel,
                'direction' => 'in',
                'chat_id' => $chatId !== '' ? $chatId : $testOutbound->chat_id,
                'message_id' => $messageId !== '' ? $messageId : null,
                'recipient' => $this->inboundSender($channel, $data, $message),
                'text' => $text,
                'status' => 'received',
                'payload' => $data,
                'is_test' => true,
            ]);

            $testClinic = $testOutbound->clinic_id !== null ? Clinic::query()->find($testOutbound->clinic_id) : null;
            if ($testClinic !== null && ! $this->isRefusal($text)) {
                $this->replyVideo->schedule($testClinic, $testOutbound->offer, $channel, (string) $testOutbound->recipient, null, true);
            }

            return;
        }

        $recipient = $this->resolveRecipient($type, $channel, $data);
        if ($recipient === null) {
            return;
        }
        $recipient->loadMissing('clinic', 'offer.clinic');

        $inbound = OutreachMessage::query()->create([
            'campaign_recipient_id' => $recipient->id,
            'offer_id' => $recipient->offer_id,
            'clinic_id' => $recipient->clinic_id,
            'channel' => $channel,
            'direction' => 'in',
            'chat_id' => $chatId !== '' ? $chatId : null,
            'message_id' => $messageId !== '' ? $messageId : null,
            'text' => $text,
            'status' => 'received',
            'payload' => $data,
        ]);

        // Заготовка автоответчика — не отклик: цепочка идёт дальше, ролик и ассистент молчат.
        if (ClinicAutoReply::matches($text) && ! $this->isRefusal($text)) {
            $inbound->forceFill(['kind' => 'auto_reply'])->save();

            return;
        }

        if ($recipient->chat_replied_at === null) {
            $recipient->chat_replied_at = now();
        }
        $recipient->chat_reply_count = (int) $recipient->chat_reply_count + 1;
        $recipient->save();

        $clinic = $recipient->clinic ?? $recipient->offer?->clinic;
        $offer = $recipient->offer;

        if ($clinic !== null && (preg_match('/^\s*(удалите|удалить|уберите)\b/iu', $text) === 1 || preg_match('/удалите\s+(нас|клинику|данные)/iu', $text) === 1)) {
            $this->optOut->requestDeletion($clinic, 'chat', $offer, $text, null);
            StopListEntry::add($channel, $recipient->contact, 'unsubscribed', null, 'Запрос на удаление в чате');
            $recipient->advance('unsubscribed');
            $this->replyDrafts->closePending($recipient->id, OutreachReplyDraft::DISMISSED);
            $this->notifyManagers($recipient, $channel, 'Запрос на удаление: '.$text, 'запрос на удаление');

            return;
        }

        if ($this->isRefusal($text)) {
            if ($clinic !== null) {
                $this->optOut->stop($clinic, 'chat', $offer);
            }
            StopListEntry::add($channel, $recipient->contact, 'unsubscribed', null, 'Ответ «СТОП» в мессенджере');
            $recipient->advance('unsubscribed');
            $this->replyDrafts->closePending($recipient->id, OutreachReplyDraft::DISMISSED);
            $this->notifyManagers($recipient, $channel, $text, 'отказ');

            return;
        }

        $this->notifyManagers($recipient, $channel, $text, 'ответ');
        $videoSent = $clinic !== null && $this->replyVideo->alreadySent($clinic->id, false, $channel, (string) $recipient->contact);
        $auto = $this->replyDrafts->answersItself($recipient, $inbound, $videoSent);
        $this->replyDrafts->open($recipient, $inbound, $auto);

        // Когда ассистент отвечает на вопрос сам, ролик вторым сообщением не шлём.
        if ($clinic !== null && ! $auto) {
            $this->replyVideo->schedule($clinic, $offer, $channel, (string) $recipient->contact, $recipient->id, false);
        }
    }

    private function isRefusal(string $text): bool
    {
        // Приветствие перед отказом и смайлы после него не должны мешать распознаванию.
        $core = (string) preg_replace('/^\s*(здравствуйте|добрый\s+(день|вечер)|доброе\s+утро|доброго\s+времени\s+суток|привет)[\s,.!)]*/iu', '', $text);
        $core = trim((string) preg_replace('/[^\p{L}\p{N}]+$/u', '', $core));

        return preg_match('/^(стоп|stop|отписаться)(?!\p{L})/iu', $core) === 1
            || preg_match('/^(удалите|удалить|уберите)(?!\p{L})/iu', $core) === 1
            || preg_match('/удалите\s+(нас|клинику|данные)/iu', $core) === 1
            || preg_match('/^(спасибо\s*,?\s*)?(нет|не\s+надо|не\s+нужно)(\s*,?\s*спасибо)?$/iu', $core) === 1
            || preg_match('/(?<!\p{L})(не\s*актуально|не\s*интересно|не\s*интересует|не\s+интересуемся|нам\s+(это\s+)?не\s+(нужно|надо)|не\s+пишите|не\s+беспокойте|отпишите\s+нас)(?!\p{L})/iu', $core) === 1;
    }

    /** @param  array<string, mixed>  $data */
    private function handleDelivered(array $data): void
    {
        $outbound = $this->resolveOutboundFromStatusEvent($data);
        if ($outbound === null) {
            return;
        }

        $updates = [];
        if ($outbound->delivered_at === null) {
            $updates['delivered_at'] = now();
        }
        if ($outbound->status === 'sent') {
            $updates['status'] = 'delivered';
        }
        if ($updates !== []) {
            $outbound->update($updates);
        }

        if ($outbound->is_test) {
            return;
        }

        $recipient = $outbound->campaign_recipient_id !== null
            ? CampaignRecipient::query()->find($outbound->campaign_recipient_id)
            : null;
        if ($recipient !== null) {
            $recipient->advance('delivered');
        }
    }

    /** @param  array<string, mixed>  $data */
    private function handleRead(array $data): void
    {
        $outbound = $this->resolveOutboundFromStatusEvent($data);
        if ($outbound === null) {
            return;
        }

        if ($outbound->is_test) {
            $outbound->update(['read_at' => now(), 'status' => 'read']);

            return;
        }

        $readAt = now();
        OutreachMessage::query()
            ->where('campaign_recipient_id', $outbound->campaign_recipient_id)
            ->where('direction', 'out')
            ->whereNull('read_at')
            ->update(['read_at' => $readAt, 'status' => 'read']);

        $recipient = $outbound->campaign_recipient_id !== null
            ? CampaignRecipient::query()->find($outbound->campaign_recipient_id)
            : null;
        if ($recipient === null) {
            return;
        }
        if ($recipient->chat_read_at === null) {
            $recipient->chat_read_at = $readAt;
        }
        $recipient->advance('opened');
    }

    /** @param  array<string, mixed>  $data */
    private function handleAccountStatus(string $type, array $data): void
    {
        $status = (string) ($data['status'] ?? '');
        if (in_array($status, self::OK_STATUSES, true)) {
            return;
        }
        $channel = match ($type) {
            'account.status' => 'telegram',
            'vk.profile.status' => 'vk',
            'max.profile.status' => 'max',
            'whatsapp.profile.status' => 'whatsapp',
            default => 'messenger',
        };
        $reason = (string) ($data['reason'] ?? $status);
        $cacheKey = "parser:messenger:alert:{$channel}";
        if (Cache::has($cacheKey)) {
            return;
        }
        Cache::put($cacheKey, true, now()->addHour());

        $title = "Аккаунт {$channel} отключён от парсера";
        $body = "{$title}: {$reason}";
        Log::warning('parser.messenger.account_status', ['channel' => $channel, 'reason' => $reason]);

        User::query()->where('role', 'superadmin')->where('status', 'active')->get()->each(function (User $admin) use ($title, $body) {
            try {
                $admin->notify(new SystemAlertNotification($title, $body));
            } catch (Throwable $e) {
                Log::warning('parser.messenger.alert_failed', ['user' => $admin->id, 'error' => $e->getMessage()]);
            }
        });
    }

    /** @param  array<string, mixed>  $data */
    private function resolveTestOutbound(array $data): ?OutreachMessage
    {
        $clientRef = (string) (($data['inReplyTo'] ?? [])['clientRef'] ?? '');
        if ($clientRef !== '' && preg_match('/^test:(\d+)$/', $clientRef, $m)) {
            return OutreachMessage::query()
                ->where('id', (int) $m[1])
                ->where('direction', 'out')
                ->where('is_test', true)
                ->first();
        }

        $sentId = (string) (($data['inReplyTo'] ?? [])['sentId'] ?? '');
        if ($sentId !== '') {
            $msg = OutreachMessage::query()->where('sent_id', $sentId)->where('direction', 'out')->where('is_test', true)->first();
            if ($msg !== null) {
                return $msg;
            }
        }

        $messageId = (string) (($data['inReplyTo'] ?? [])['messageId'] ?? '');
        if ($messageId !== '') {
            $msg = OutreachMessage::query()->where('sent_id', $messageId)->where('direction', 'out')->where('is_test', true)->first();
            if ($msg !== null) {
                return $msg;
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $data */
    private function resolveRecipient(string $type, string $channel, array $data): ?CampaignRecipient
    {
        $inReplyTo = (array) ($data['inReplyTo'] ?? []);
        $clientRef = (string) ($inReplyTo['clientRef'] ?? '');
        if ($clientRef !== '' && preg_match('/^cr:(\d+)$/', $clientRef, $m)) {
            $found = CampaignRecipient::query()->find((int) $m[1]);
            if ($found !== null) {
                return $found;
            }
        }

        $sentId = (string) ($inReplyTo['sentId'] ?? '');
        if ($sentId !== '') {
            $msg = OutreachMessage::query()->where('sent_id', $sentId)->where('direction', 'out')->first();
            if ($msg?->campaign_recipient_id !== null) {
                return CampaignRecipient::query()->find($msg->campaign_recipient_id);
            }
        }

        $messageId = (string) ($inReplyTo['messageId'] ?? '');
        if ($messageId !== '') {
            $msg = OutreachMessage::query()->where('sent_id', $messageId)->where('direction', 'out')->first();
            if ($msg?->campaign_recipient_id !== null) {
                return CampaignRecipient::query()->find($msg->campaign_recipient_id);
            }
        }

        if (! str_ends_with($type, '.received')) {
            return null;
        }

        $chatId = $this->chatIdFromInbound($type, $channel, $data, (array) ($data['message'] ?? []));
        if ($chatId === '') {
            return null;
        }

        $latest = OutreachMessage::query()
            ->where('channel', $channel)
            ->where('chat_id', $chatId)
            ->where('direction', 'out')
            ->latest('id')
            ->first();

        return $latest?->campaign_recipient_id !== null
            ? CampaignRecipient::query()->find($latest->campaign_recipient_id)
            : null;
    }

    private function channelFromType(string $type): ?string
    {
        return match (true) {
            str_starts_with($type, 'vk.') => 'vk',
            str_starts_with($type, 'max.') => 'max',
            str_starts_with($type, 'whatsapp.') => 'whatsapp',
            str_contains($type, 'message.') => 'telegram',
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $message
     */
    private function chatIdFromInbound(string $type, string $channel, array $data, array $message): string
    {
        return match ($channel) {
            'telegram' => (string) (($data['chat']['id'] ?? $message['chatId'] ?? '')),
            'vk' => (string) ($message['peerId'] ?? ''),
            'max' => (string) ($message['chatId'] ?? $data['chatId'] ?? ''),
            'whatsapp' => (string) ($message['chatJid'] ?? ''),
            default => '',
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $message
     */
    private function inboundSender(string $channel, array $data, array $message): ?string
    {
        return match ($channel) {
            'telegram' => filled($message['from']['username'] ?? null)
                ? '@'.$message['from']['username']
                : (string) ($data['chat']['title'] ?? $message['from']['phone'] ?? $data['chat']['id'] ?? ''),
            'vk' => filled($message['fromId'] ?? null) ? 'vk.com/id'.$message['fromId'] : null,
            'max' => (string) ($message['senderId'] ?? $message['from']['phone'] ?? $message['phone'] ?? ''),
            'whatsapp' => (string) ($message['fromPhone'] ?? $message['phone'] ?? $message['chatJid'] ?? ''),
            default => null,
        } ?: null;
    }

    /** @param  array<string, mixed>  $data */
    private function resolveOutboundFromStatusEvent(array $data): ?OutreachMessage
    {
        $sent = (array) ($data['sent'] ?? []);
        $sentId = (string) ($sent['sentId'] ?? $data['messageId'] ?? '');
        $clientRef = (string) ($sent['clientRef'] ?? $data['clientRef'] ?? '');

        if ($sentId !== '') {
            $outbound = OutreachMessage::query()->where('sent_id', $sentId)->where('direction', 'out')->first();
            if ($outbound !== null) {
                return $outbound;
            }
        }
        if ($clientRef !== '' && preg_match('/^cr:(\d+)$/', $clientRef, $m)) {
            $outbound = OutreachMessage::query()
                ->where('campaign_recipient_id', (int) $m[1])
                ->where('direction', 'out')
                ->latest('id')
                ->first();
            if ($outbound !== null) {
                return $outbound;
            }
        }
        if ($clientRef !== '' && preg_match('/^test:(\d+)$/', $clientRef, $m)) {
            return OutreachMessage::query()->where('id', (int) $m[1])->where('direction', 'out')->where('is_test', true)->first();
        }

        return null;
    }

    private function notifyManagers(CampaignRecipient $recipient, string $channel, string $text, string $kind = 'ответ'): void
    {
        $recipient->loadMissing('offer.clinic', 'offer.creator');
        $clinic = $recipient->offer?->clinic?->name ?? 'Клиника';
        $snippet = Str::limit(trim($text), 200, '…');
        $label = Campaign::CHANNELS[$channel] ?? $channel;
        $body = "Клиника {$clinic} ({$kind}) в {$label}: {$snippet}";
        // Живой ответ разбирают в диалогах, отказ и удаление — в карточке КП.
        $url = match (true) {
            $kind === 'ответ' => route('crm.dialogs'),
            $recipient->offer_id !== null => route('admin.offers.show', $recipient->offer_id),
            default => route('admin.offers.index'),
        };

        $userIds = User::query()
            ->where('status', 'active')
            ->where(fn ($q) => $q->where('role', 'superadmin')->orWhere('id', (int) $recipient->offer?->created_by))
            ->pluck('id');

        foreach ($userIds as $userId) {
            UserNotification::query()->create([
                'user_id' => $userId,
                'type' => 'offer_messenger_reply',
                'title' => 'Ответ на КП в мессенджере',
                'body' => $body,
                'url' => $url,
            ]);
        }

        $email = $this->settings->manager()['email'];
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Mail::raw("{$body}\n\nКП: {$url}", fn ($m) => $m->to($email)->subject("Ответ на КП: {$clinic}"));
        }
    }
}
