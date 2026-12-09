<?php

namespace App\Http\Controllers;

use App\Mail\ClinicConnectedMail;
use App\Models\Offer;
use App\Models\User;
use App\Services\Monetization\ClinicTrialService;
use App\Services\Monetization\MonetizationSettings;
use App\Services\Organization\ClaimVerification;
use App\Services\Organization\OrganizationClaimService;
use App\Services\Seo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Подключение клиники по КП: вход, подтверждение email (и SMS-код, если доступен), принятие соглашения
 * и согласие на публикацию. Кто вошёл через соцсеть, задаёт пароль на последнем шаге, чтобы входить и по e-mail.
 */
class ClaimOfferController extends Controller
{
    public function show(Request $request, string $token, OrganizationClaimService $claims, ClaimVerification $verification, ClinicTrialService $trials, MonetizationSettings $monetization, Seo $seo): Response|RedirectResponse
    {
        $offer = $this->offer($token);
        $preview = $claims->preview($offer);

        if (! $preview['claimable']) {
            return redirect()->to($offer->url())->with('error', $preview['reason']);
        }
        $user = $request->user();
        $offer->loadMissing('clinic.organization');
        $trialReason = $offer->clinic->organization ? $trials->ineligibleReason($offer->clinic->organization, $offer->clinic) : null;

        // Гость вернётся сюда и после входа через Яндекс, VK или MAX, а не только по паролю.
        if ($user === null || ! $user->hasVerifiedEmail()) {
            $request->session()->put('url.intended', route('offer.claim.show', ['token' => $token]));
        }

        return Inertia::render('Offer/Claim', [
            'seo' => $seo->private('Подключение клиники'),
            'offer_token' => $token,
            'clinic_name' => $preview['clinic_name'],
            'organization_name' => $preview['organization_name'],
            'published' => in_array($offer->clinic->status, ['approved', 'published', 'hidden'], true),
            'authenticated' => $user !== null,
            'email_verified' => (bool) $user?->hasVerifiedEmail(),
            'email' => $user?->email,
            'register_url' => route('register.clinic', ['offer' => $token]),
            'verify_url' => route('verification.notice'),
            'agreement_url' => $trials->agreementUrl(),
            'stop_url' => filled($offer->short_code) ? route('offer.stop', ['code' => $offer->short_code]) : null,
            'needs_password' => $user !== null && $this->needsPassword($user),
            'trial' => [
                'enabled' => $monetization->trialEnabled() && $trialReason === null,
                'days' => $monetization->trialDays(),
                'reason' => $monetization->trialEnabled() ? $trialReason : null,
            ],
            'sms' => [
                'required' => $user !== null && $verification->required($offer),
                'phone' => $verification->maskedPhone($offer),
                'verified' => $user !== null && $verification->verified($offer, $user),
            ],
        ]);
    }

    /** Отправить SMS-код на мобильный номер клиники из карточки. */
    public function sendCode(Request $request, string $token, ClaimVerification $verification): RedirectResponse
    {
        $offer = $this->offer($token);
        abort_unless($verification->required($offer), 404);

        try {
            $verification->send($offer, $request->user());
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Код отправлен на номер клиники '.$verification->maskedPhone($offer).'.');
    }

    public function store(Request $request, string $token, OrganizationClaimService $claims, ClaimVerification $verification, ClinicTrialService $trials): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user, 403);

        $needsPassword = $this->needsPassword($user);
        $data = $request->validate([
            'confirm' => ['accepted'],
            'agreement' => ['accepted'],
            'publish' => ['accepted'],
            'code' => ['nullable', 'string', 'max:10'],
            'password' => $needsPassword ? ['required', 'confirmed', Password::min(8)->letters()->numbers()] : ['prohibited'],
        ], [
            'confirm.accepted' => 'Подтвердите, что вы уполномочены управлять этой клиникой.',
            'agreement.accepted' => 'Нужно принять соглашение с клиникой.',
            'publish.accepted' => 'Нужно согласие на публикацию карточки после проверки.',
            'password.required' => 'Придумайте пароль — с ним вы сможете входить в кабинет по e-mail.',
            'password.confirmed' => 'Пароли не совпадают.',
            'password.prohibited' => 'Пароль уже задан, его можно сменить в профиле.',
        ]);

        if (! $user->hasVerifiedEmail()) {
            $request->session()->put('url.intended', route('offer.claim.show', ['token' => $token]));

            return redirect()->route('verification.notice')->with('error', 'Сначала подтвердите e-mail — так мы убедимся, что доступ к кабинету получите именно вы.');
        }

        $offer = $this->offer($token);
        if ($verification->required($offer) && ! $verification->verified($offer, $user)) {
            try {
                if (! $request->filled('code') || ! $verification->verify($offer, $user, (string) $request->input('code'))) {
                    return back()->withErrors(['code' => 'Неверный код из SMS.']);
                }
            } catch (RuntimeException $e) {
                return back()->withErrors(['code' => $e->getMessage()]);
            }
        }

        $organization = $claims->claim($offer, $user, $request);
        if ($needsPassword) {
            $user->update(['password' => $data['password']]);
        }
        $clinic = $offer->clinic->fresh();
        $trial = $trials->request($organization, $clinic, $user, $request);
        $this->sendConnectedMail($user->fresh(), (string) $clinic->name);

        // Карточка уже прошла модерацию и видна на сайте: она остаётся опубликованной, правки владельца пойдут через модерацию.
        if (in_array($clinic->status, ['approved', 'published', 'hidden'], true)) {
            if ($trial) {
                $trials->activateIfRequested($clinic);
            }

            return redirect()->route('cabinet.dashboard')->with('success', 'Клиника подключена. Изменения в карточке публикуются после проверки модератором.');
        }

        return redirect()->route('cabinet.dashboard')->with('success', 'Клиника подключена и отправлена на проверку. После одобрения опубликуйте карточку в кабинете.');
    }

    private function offer(string $token): Offer
    {
        $offer = Offer::findByToken($token);
        abort_unless($offer, 404);

        return $offer;
    }

    /** Пароль нужен тому, кто вошёл через соцсеть и указал настоящий e-mail: без пароля по e-mail не войти. */
    private function needsPassword(User $user): bool
    {
        return blank($user->password) && ! $user->usesPlaceholderEmail();
    }

    /** Памятка, как входить в кабинет. Ошибка почты не должна мешать подключению. */
    private function sendConnectedMail(User $user, string $clinicName): void
    {
        if ($user->usesPlaceholderEmail() || blank($user->email)) {
            return;
        }

        try {
            Mail::to($user->email)->send(new ClinicConnectedMail(
                clinicName: $clinicName,
                email: (string) $user->email,
                hasPassword: filled($user->password),
                providers: $user->socialAccounts()->pluck('provider')->all(),
            ));
        } catch (\Throwable $e) {
            Log::warning('clinic connected mail failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
        }
    }
}
