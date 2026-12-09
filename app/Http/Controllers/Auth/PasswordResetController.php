<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Mail\PasswordChangedMail;
use App\Services\Audit;
use App\Services\Auth\RecoveryContacts;
use App\Services\Auth\RecoveryLinkSender;
use App\Services\Seo;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Inertia\Response;

class PasswordResetController extends Controller
{
    public function __construct(private readonly Seo $seo) {}

    public function requestForm(): Response
    {
        return $this->page('Auth/ForgotPassword', [], $this->seo->private('Восстановление пароля'));
    }

    /**
     * Ссылка восстановления по e-mail или по номеру телефона. По номеру ссылка уходит в Telegram, WhatsApp или MAX,
     * только если номер подтверждён перепиской с клиникой владельца. Ответ одинаковый, найден аккаунт или нет.
     */
    public function sendLink(Request $request, RecoveryContacts $contacts, RecoveryLinkSender $sender): RedirectResponse
    {
        $login = trim((string) ($request->input('login') ?? $request->input('email') ?? ''));
        if ($login === '') {
            return back()->withErrors(['login' => 'Введите e-mail или телефон.', 'email' => 'Введите e-mail.']);
        }

        if (str_contains($login, '@')) {
            if (filter_var($login, FILTER_VALIDATE_EMAIL) === false) {
                return back()->withErrors(['login' => 'Некорректный e-mail.', 'email' => 'Некорректный e-mail.']);
            }
            $status = Password::sendResetLink(['email' => strtolower($login)]);

            return in_array($status, [Password::RESET_LINK_SENT, Password::INVALID_USER], true)
                ? back()->with('success', 'Если аккаунт с таким e-mail существует, мы отправили ссылку для сброса пароля.')
                : back()->withErrors(['login' => 'Ссылку недавно уже отправляли. Подождите минуту и попробуйте снова.']);
        }

        $digits = preg_replace('/\D+/', '', $login) ?? '';
        if (strlen($digits) < 10 || strlen($digits) > 11) {
            return back()->withErrors(['login' => 'Введите e-mail или телефон в формате +7 900 000-00-00.']);
        }

        $keys = ['password-recovery:phone:'.substr($digits, -10), 'password-recovery:ip:'.$request->ip()];
        foreach ($keys as $key) {
            if (RateLimiter::tooManyAttempts($key, 3)) {
                return back()->withErrors(['login' => 'Слишком много запросов. Попробуйте через час или напишите в поддержку.']);
            }
        }
        foreach ($keys as $key) {
            RateLimiter::hit($key, 3600);
        }

        foreach ($contacts->ownersByPhone($login) as $match) {
            $sender->send($match['user'], $match['contact'], 'forgot_phone');
        }

        return back()->with('success', 'Если номер подтверждён в кабинете клиники, мы отправили ссылку в Telegram, WhatsApp или MAX на этот номер. Если к аккаунту привязан VK ID, MAX или Яндекс ID, можно просто войти через них.');
    }

    public function resetForm(Request $request, string $token): Response
    {
        return $this->page('Auth/ResetPassword', [
            'token' => $token,
            'email' => $request->string('email')->toString(),
        ], $this->seo->private('Новый пароль'));
    }

    public function reset(Request $request): RedirectResponse
    {
        $request->validate([
            'token' => 'required',
            'email' => 'required|email',
            'password' => ['required', 'confirmed', PasswordRule::min(8)->letters()->numbers()],
        ], [
            'password.confirmed' => 'Пароли не совпадают.',
        ]);

        $status = Password::reset(
            [
                'email' => strtolower($request->string('email')->toString()),
                'password' => $request->string('password')->toString(),
                'password_confirmation' => $request->string('password_confirmation')->toString(),
                'token' => $request->string('token')->toString(),
            ],
            function ($user, string $password) {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                ])->save();

                event(new PasswordReset($user));
                Audit::log('auth.password_reset', $user);

                if (! $user->usesPlaceholderEmail()) {
                    try {
                        Mail::to($user->email)->send(new PasswordChangedMail(route('login'), route('login-help.show')));
                    } catch (\Throwable $e) {
                        Log::warning('password changed mail failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
                    }
                }
            },
        );

        return $status === Password::PASSWORD_RESET
            ? redirect()->route('login')->with('success', 'Пароль обновлён. Войдите с новым паролем.')
            : back()->withErrors(['email' => 'Ссылка недействительна или просрочена.']);
    }
}
