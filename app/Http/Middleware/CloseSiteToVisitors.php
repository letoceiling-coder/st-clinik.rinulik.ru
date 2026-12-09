<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Session\Middleware\StartSession;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class CloseSiteToVisitors
{
    /**
     * Что работает при закрытом сайте: вход администраторов, служебные уведомления,
     * отписка от рассылок и документы вместе с обращениями о персональных данных.
     *
     * @var list<string>
     */
    private const ALWAYS_OPEN = [
        'login',
        'logout',
        'forgot-password',
        'login-help',
        'password/*',
        'admin',
        'admin/*',
        'webhooks/*',
        'payments/tbank/webhook',
        'unsubscribe/*',
        'broadcast/unsubscribe/*',
        'broadcast/clinic-unsubscribe/*',
        'o/*/stop',
        'o/*/delete',
        'privacy',
        'consent',
        'cookies',
        'marketing-consent',
        'offer',
        'terms',
        'clinic-agreement',
        'review-rules',
        'privacy-request',
        'robots.txt',
    ];

    /**
     * Путь подключения клиники по КП: предложение, демо, подключение, регистрация клиники, вход через соцсети,
     * подтверждение почты и кабинет. Доступ в кабинет дальше проверяет его собственный middleware.
     *
     * @var list<string>
     */
    private const CLINIC_CONNECT = [
        'o/*',
        'offer/*',
        'demo/*',
        'demo-exit',
        'register/clinic',
        'auth/*',
        'email/*',
        'account/email/confirm/*',
        'invite/staff/*',
        'clinic-cabinet',
        'clinic-cabinet/*',
    ];

    /**
     * Профиль (пароль, почта, соцсети) открыт представителям клиник, остальной личный кабинет пациента — нет.
     *
     * @var list<string>
     */
    private const CLINIC_ACCOUNT = [
        'account/profile',
        'account/password',
        'account/email',
        'account/social/*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('site.closed') || $request->is(...self::ALWAYS_OPEN) || $request->is(...self::CLINIC_CONNECT)) {
            return $next($request);
        }

        // У API нет сессии: поднимаем её только здесь, чтобы узнать администратора.
        if (! $request->hasSession()) {
            return app(Pipeline::class)
                ->send($request)
                ->through([EncryptCookies::class, StartSession::class])
                ->then(fn (Request $request) => $this->isAdmin($request) ? $next($request) : $this->closed($request));
        }

        return $this->isAdmin($request) || $this->isClinicAccountPage($request) ? $next($request) : $this->closed($request);
    }

    private function isClinicAccountPage(Request $request): bool
    {
        return $request->is(...self::CLINIC_ACCOUNT) && $request->user()?->role === 'clinic_owner';
    }

    private function isAdmin(Request $request): bool
    {
        $user = $request->user() ?? auth('web')->user();
        if ($user === null) {
            return false;
        }

        return $user->hasAnyAdminPermission()
            || in_array(strtolower((string) $user->email), config('site.preview_emails', []), true);
    }

    private function closed(Request $request): Response
    {
        // Запрос из Inertia: нужна полная загрузка страницы, а не окно с HTML поверх сайта.
        if ($request->header('X-Inertia')) {
            return Inertia::location($request->isMethod('GET') ? $request->fullUrl() : url('/'));
        }

        if ($request->is('api/*') || $request->expectsJson()) {
            return response()->json(['message' => 'Сайт временно закрыт: идёт разработка.'], 503);
        }

        return response()->view('closed', [
            'operator' => config('legal.operator'),
            'signedIn' => $request->user() !== null,
        ], 503, ['Retry-After' => '86400', 'X-Robots-Tag' => 'noindex, nofollow']);
    }
}
