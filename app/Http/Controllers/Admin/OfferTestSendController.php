<?php

namespace App\Http\Controllers\Admin;

use App\Mail\OfferMail;
use App\Models\Campaign;
use App\Models\Offer;
use App\Models\OutreachMessage;
use App\Rules\RussianPhone;
use App\Services\Offers\ContactValidator;
use App\Services\Offers\MessengerOfferSender;
use App\Services\Offers\OfferDispatchService;
use App\Services\Offers\OutreachGate;
use App\Services\Offers\OutreachRateGuard;
use App\Services\Offers\PhonePresenceChecker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Inertia\Response;
use RuntimeException;

class OfferTestSendController extends AdminController
{
    private const CHANNELS = ['telegram', 'max', 'vk', 'email'];

    public function index(OutreachRateGuard $guard): Response
    {
        $offers = Offer::query()->with(['clinic:id,name', 'templateVersion.template:id,presentation_path'])->latest('id')->limit(50)->get()->map(fn (Offer $o) => [
            'id' => $o->id,
            'clinic' => $o->clinic?->name,
            'status' => $o->status,
            'has_presentation' => filled($o->templateVersion?->template?->presentation_path),
        ])->values();

        $messages = OutreachMessage::query()->where('is_test', true)->latest('id')->limit(30)->get()->map(fn (OutreachMessage $m) => [
            'id' => $m->id,
            'direction' => $m->direction,
            'channel' => $m->channel,
            'recipient' => $m->recipient,
            'text' => $m->text,
            'status' => $m->status,
            'error' => $m->error,
            'created_at' => $m->created_at?->format('d.m.Y H:i'),
        ])->values();

        return $this->render('Admin/OfferTestSend', 'Тест отправки КП', [
            'offers' => $offers,
            'channels' => array_intersect_key(Campaign::CHANNELS, array_flip(self::CHANNELS)),
            'limits' => config('outreach.limits'),
            'messages' => $messages,
            'check_labels' => $this->checkLabels(),
            'rate_status' => $guard->status(),
        ]);
    }

    public function preview(
        Request $request,
        ContactValidator $validator,
        MessengerOfferSender $messenger,
        PhonePresenceChecker $presence,
    ): JsonResponse {
        $data = $request->validate([
            'offer_id' => ['required', 'integer', 'exists:offers,id'],
            'channel' => ['required', Rule::in(self::CHANNELS)],
            'recipient' => ['required', 'string', 'max:255'],
            'custom_text' => ['nullable', 'string', 'max:20000'],
            'attach_presentation' => ['boolean'],
        ]);

        $offer = Offer::query()->with('templateVersion.template')->findOrFail($data['offer_id']);
        $textMeta = $this->textMeta($offer, $data['channel'], $data['custom_text'] ?? null, $messenger, (bool) ($data['attach_presentation'] ?? false));
        // Номер телефона проверяется один раз и через лимитер проверок (phone_check), а не повторно валидатором.
        $phone = $this->mobilePhone($data['channel'], $data['recipient']);
        $check = $validator->checkValue($data['channel'], $data['recipient'], remote: $phone === null);
        $presenceResult = $phone !== null ? $presence->checkRecipient($phone, $data['channel']) : null;
        if ($presenceResult !== null && $presenceResult['exists'] !== null) {
            $check['status'] = $presenceResult['exists'] ? 'ok' : 'not_found';
            $check['note'] = $presenceResult['note'];
        }

        return response()->json([
            'text' => $textMeta,
            'check' => $check,
            'presence' => $presenceResult,
        ]);
    }

    public function send(
        Request $request,
        ContactValidator $validator,
        MessengerOfferSender $messenger,
        OfferDispatchService $dispatch,
        OutreachRateGuard $guard,
        OutreachGate $gate,
    ): RedirectResponse {
        $data = $request->validate([
            'offer_id' => ['required', 'integer', 'exists:offers,id'],
            'channel' => ['required', Rule::in(self::CHANNELS)],
            'recipient' => ['required', 'string', 'max:255'],
            'custom_text' => ['nullable', 'string', 'max:20000'],
            'attach_presentation' => ['boolean'],
        ]);

        $offer = Offer::query()->with(['clinic', 'templateVersion.template'])->findOrFail($data['offer_id']);
        $check = $validator->checkValue($data['channel'], $data['recipient'], remote: $this->mobilePhone($data['channel'], $data['recipient']) === null);
        if (in_array($check['status'], ['service', 'bot', 'invalid', 'not_found'], true)) {
            return back()->with('error', $check['note'] ?? 'Контакт недоступен.');
        }
        $recipient = $check['normalized'] ?? $data['recipient'];

        $attachPresentation = (bool) ($data['attach_presentation'] ?? false);
        $textMeta = $this->textMeta($offer, $data['channel'], $data['custom_text'] ?? null, $messenger, $attachPresentation);
        if ($textMeta['over_limit'] ?? false) {
            return back()->with('error', "Текст длиннее лимита канала: {$textMeta['count']} из {$textMeta['limit']}");
        }

        if ($data['channel'] === 'email') {
            if (! $dispatch->emailConfigured()) {
                return back()->with('error', 'Не настроена почта для КП.');
            }
            $snapshot = (array) $offer->snapshot;
            $message = OutreachMessage::query()->create([
                'offer_id' => $offer->id,
                'clinic_id' => $offer->clinic_id,
                'channel' => 'email',
                'direction' => 'out',
                'recipient' => $recipient,
                'text' => (string) ($textMeta['body_text'] ?? ''),
                'status' => 'queued',
                'is_test' => true,
                'sent_by' => $request->user()?->id,
            ]);
            $mail = new OfferMail(
                subjectLine: (string) ($snapshot['email_subject'] ?? ''),
                bodyHtml: str_replace('{unsubscribe_link}', '(ссылка отписки)', (string) ($snapshot['email_html'] ?? '')),
                bodyText: str_replace('{unsubscribe_link}', '(ссылка отписки)', (string) ($snapshot['email_text'] ?? '')),
                unsubscribeUrl: '(ссылка отписки)',
                pixelUrl: null,
                preheader: (string) ($snapshot['email_preheader'] ?? ''),
                stopUrl: route('offer.stop', ['code' => $offer->short_code]),
                offerUrl: $offer->shortUrl() ?: null,
            );
            $wait = $guard->wait('send', 'email');
            if ($wait > 0) {
                $message->update(['status' => 'failed', 'error' => "Лимит email: следующая отправка через {$wait} с"]);

                return back()->with('error', "Лимит email: следующая отправка через {$wait} с");
            }
            try {
                $gate->assertCanSend('email', $recipient, true);
                Mail::mailer('offers')->to($recipient)->send($mail);
                $guard->hit('send', 'email');
                $message->update(['status' => 'sent']);
            } catch (\Throwable $e) {
                $message->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000)]);

                return back()->with('error', 'Не удалось отправить тестовое письмо.');
            }

            return back()->with('success', 'Тестовое письмо отправлено.');
        }

        $text = (string) ($textMeta['body'] ?? '');
        $message = OutreachMessage::query()->create([
            'offer_id' => $offer->id,
            'clinic_id' => $offer->clinic_id,
            'channel' => $data['channel'],
            'direction' => 'out',
            'recipient' => $recipient,
            'text' => $text,
            'status' => 'queued',
            'is_test' => true,
            'sent_by' => $request->user()?->id,
        ]);

        try {
            $pack = $attachPresentation
                ? $messenger->presentationForOffer($offer, $data['channel'], $text, true)
                : ['media' => [], 'presentation_skipped' => null];
            $messenger->sendRaw(
                $data['channel'],
                $recipient,
                $text,
                'test:'.$message->id,
                $request->user(),
                [
                    'outreach_message_id' => $message->id,
                    'offer_id' => $offer->id,
                    'clinic_id' => $offer->clinic_id,
                    'presentation_skipped' => $pack['presentation_skipped'],
                ],
                $pack['media'],
            );
        } catch (RuntimeException $e) {
            $message->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000)]);

            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Тестовое сообщение отправлено.');
    }

    /** Мобильный номер получателя для Telegram/MAX или null. */
    private function mobilePhone(string $channel, string $recipient): ?string
    {
        if (! in_array($channel, ['telegram', 'max'], true) || ! RussianPhone::isValid($recipient)) {
            return null;
        }
        $normalized = RussianPhone::normalize($recipient);

        return preg_match('/^\+79\d{9}$/', $normalized) === 1 ? $normalized : null;
    }

    /** @return array<string, string> */
    private function checkLabels(): array
    {
        return [
            'ok' => 'проверен',
            'unchecked' => 'не проверен',
            'not_found' => 'не найден',
            'service' => 'служебный',
            'bot' => 'бот',
            'invalid' => 'неверный формат',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function textMeta(Offer $offer, string $channel, ?string $custom, MessengerOfferSender $messenger, bool $attachPresentation = false): array
    {
        if (in_array($channel, ['telegram', 'max', 'vk'], true)) {
            $body = $messenger->composeText($offer, $custom, $channel);
            $limit = (int) config("outreach.limits.{$channel}", 4096);
            $count = mb_strlen($body);
            $pack = $attachPresentation ? $messenger->presentationForOffer($offer, $channel, $body, true) : ['media' => [], 'presentation_skipped' => null];
            $hasPdf = filled($offer->templateVersion?->template?->presentation_path);

            return [
                'body' => $body,
                'count' => $count,
                'limit' => $limit,
                'over_limit' => $count > $limit,
                'presentation' => [
                    'has_pdf' => $hasPdf,
                    'link' => $hasPdf ? route('offer.presentation', ['code' => $offer->short_code]) : null,
                    'will_attach' => $pack['media'] !== [],
                    'skipped' => $pack['presentation_skipped'],
                ],
            ];
        }

        $snapshot = (array) $offer->snapshot;
        $subject = (string) ($snapshot['email_subject'] ?? '');
        $bodyText = (string) ($snapshot['email_text'] ?? '');
        $bodyHtml = (string) ($snapshot['email_html'] ?? '');
        $htmlKb = (int) ceil(strlen($bodyHtml) / 1024);
        $htmlLimit = (int) config('outreach.limits.email_html_kb', 90);

        return [
            'subject' => $subject,
            'body_text' => $bodyText,
            'html_kb' => $htmlKb,
            'count' => mb_strlen($bodyText),
            'limit' => $htmlLimit,
            'over_limit' => $htmlKb > $htmlLimit,
        ];
    }
}
