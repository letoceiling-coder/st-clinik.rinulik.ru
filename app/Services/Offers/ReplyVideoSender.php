<?php

namespace App\Services\Offers;

use App\Exceptions\MessengerDeferredException;
use App\Exceptions\OutreachBlockedException;
use App\Jobs\SendReplyVideoJob;
use App\Models\CampaignRecipient;
use App\Models\Clinic;
use App\Models\Offer;
use App\Models\OutreachMessage;
use App\Models\StopListEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Короткий ролик клинике после её первого ответа в мессенджере: один раз на клинику,
 * в дневное окно её региона и никогда после отказа или запроса на удаление.
 */
class ReplyVideoSender
{
    public const KIND = 'reply_video';

    /** @var list<string> */
    private const CHANNELS = ['telegram', 'whatsapp', 'max', 'vk'];

    public function __construct(
        private readonly MessengerOfferSender $sender,
    ) {}

    public function schedule(Clinic $clinic, ?Offer $offer, string $channel, string $to, ?int $recipientId, bool $isTest): void
    {
        if (! $this->enabled() || ! in_array($channel, self::CHANNELS, true) || trim($to) === '' || $this->alreadySent($clinic->id, $isTest, $channel, $to)) {
            return;
        }

        SendReplyVideoJob::dispatch($clinic->id, $offer?->id, $channel, $to, $recipientId, $isTest)
            ->delay($this->sendAt($clinic));
    }

    public function send(int $clinicId, ?int $offerId, string $channel, string $to, ?int $recipientId, bool $isTest): void
    {
        $clinic = Clinic::query()->find($clinicId);
        if ($clinic === null || ! $this->enabled() || $this->alreadySent($clinicId, $isTest, $channel, $to) || $this->stopped($clinic, $channel, $to, $recipientId, $isTest)) {
            return;
        }

        $at = $this->sendAt($clinic, withPause: false);
        if ($at->isFuture()) {
            SendReplyVideoJob::dispatch($clinicId, $offerId, $channel, $to, $recipientId, $isTest)->delay($at);

            return;
        }

        $offer = $offerId !== null ? Offer::query()->find($offerId) : null;
        $text = $this->text($offer);
        $clientRef = $isTest ? 'test:video:'.$clinicId.':'.$channel.':'.now()->timestamp : 'video:'.$clinicId;
        $context = [
            'campaign_recipient_id' => $isTest ? null : $recipientId,
            'offer_id' => $offer?->id,
            'clinic_id' => $clinicId,
            'is_reply' => true,
        ];
        $media = [['type' => 'video', 'url' => url((string) config('outreach.reply_video.path')), 'fileName' => 'mirklinik.mp4']];

        try {
            $message = $this->sender->sendRaw($channel, $to, $text, $clientRef, null, $context, $media);
        } catch (OutreachBlockedException $e) {
            Log::info('Ролик после ответа не отправлен: получатель вне списка тестовых', ['clinic_id' => $clinicId, 'channel' => $channel]);

            return;
        } catch (MessengerDeferredException $e) {
            // Лимит или отключённый аккаунт: ролик повторит джоба, текстом его не подменяем.
            throw $e;
        } catch (RuntimeException $e) {
            // Мессенджер не принял видео: отправляем текст со ссылкой на страницу, где ролик есть.
            if ($offer === null) {
                throw $e;
            }
            Log::warning('Ролик после ответа не принят, отправляем ссылку', ['clinic_id' => $clinicId, 'channel' => $channel, 'error' => $e->getMessage()]);
            $message = $this->sender->sendRaw($channel, $to, $text, $clientRef, null, $context);
        }

        $message->forceFill(['kind' => self::KIND])->save();
    }

    /**
     * Клинике ролик уходит один раз. Тестовые отправки считаются по каждому получателю и каналу,
     * иначе второй тестовый номер той же клиники ролика не получит.
     */
    public function alreadySent(int $clinicId, bool $isTest, ?string $channel = null, ?string $to = null): bool
    {
        return OutreachMessage::query()
            ->where('clinic_id', $clinicId)
            ->where('kind', self::KIND)
            ->where('is_test', $isTest)
            ->when($isTest && $channel !== null && $to !== null, fn ($query) => $query->where('channel', $channel)->where('recipient', $to))
            ->exists();
    }

    private function stopped(Clinic $clinic, string $channel, string $to, ?int $recipientId, bool $isTest): bool
    {
        if ($isTest) {
            return false;
        }
        if (in_array($clinic->outreach_status, ['refused', 'data_deleted', 'connected'], true) || StopListEntry::blocks($channel, $to)) {
            return true;
        }

        return $recipientId !== null
            && CampaignRecipient::query()->whereKey($recipientId)->where('status', 'unsubscribed')->exists();
    }

    /** Ближайший момент в окне from_hour–to_hour по времени региона клиники; сразу после ответа — с небольшой паузой. */
    private function sendAt(Clinic $clinic, bool $withPause = true): CarbonImmutable
    {
        $config = (array) config('outreach.reply_video');
        $tz = $clinic->outreachTimezone();
        $now = CarbonImmutable::now($tz);
        $from = (int) ($config['from_hour'] ?? 9);
        $to = (int) ($config['to_hour'] ?? 20);
        $pause = $withPause ? random_int((int) ($config['delay_min'] ?? 20), (int) ($config['delay_max'] ?? 60)) : 0;

        $candidate = $now->addSeconds($pause);
        if ($candidate->hour >= $from && $candidate->hour < $to) {
            return $candidate->utc();
        }

        $start = $candidate->setTime($from, 0)->addSeconds(random_int(0, 1800));
        if ($candidate->hour >= $to) {
            $start = $start->addDay();
        }

        return $start->utc();
    }

    private function text(?Offer $offer): string
    {
        $text = (string) config('outreach.reply_video.text');
        $link = $offer?->shortUrl() ?? '';
        $values = [
            '{offer_link}' => $link,
            '{stop_link}' => $link !== '' && filled($offer?->short_code) ? route('offer.stop', ['code' => $offer->short_code]) : '',
            '{org.name}' => (string) ($offer?->clinic?->name ?? ''),
            '{faq_link}' => route('alias.faq'),
        ];

        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            if (($values['{offer_link}'] === '' && str_contains($line, '{offer_link}'))
                || ($values['{stop_link}'] === '' && str_contains($line, '{stop_link}'))) {
                continue;
            }
            $lines[] = strtr($line, $values);
        }

        return trim(implode("\n", $lines));
    }

    private function enabled(): bool
    {
        return (bool) config('outreach.reply_video.enabled', false) && filled(config('outreach.reply_video.path'));
    }
}
