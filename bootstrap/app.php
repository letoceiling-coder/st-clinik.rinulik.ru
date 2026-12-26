<?php

use App\Http\Controllers\MediaFileController;
use App\Http\Middleware\CloseSiteToVisitors;
use App\Http\Middleware\EnsureActiveUser;
use App\Http\Middleware\FinalizeMaxMiniAppResponse;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\PrepareMaxMiniAppSession;
use App\Http\Middleware\RequireCabinetAbility;
use App\Http\Middleware\RequireClinicOwner;
use App\Http\Middleware\RequirePermission;
use App\Http\Middleware\SeoHeaders;
use App\Http\Middleware\SetCurrentCity;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Sentry\Laravel\Integration;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // Фото из закрытого бакета: без web-группы (сессия, город, закрытие сайта картинкам не нужны).
            Route::get('/media/{path}', MediaFileController::class)
                ->where('path', 'clinic-photos/[0-9]+/[A-Za-z0-9._-]+')
                ->name('media.show');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        $middleware->prependToGroup('web', PrepareMaxMiniAppSession::class);
        $middleware->encryptCookies(except: ['city', 'city_confirmed']);

        $middleware->validateCsrfTokens(except: [
            'payments/tbank/webhook',
            'unsubscribe/*',
            'webhooks/max',
            'webhooks/vk',
            'webhooks/parser',
            'webhooks/telegram-bot',
        ]);

        $middleware->web(append: [
            SetCurrentCity::class,
            HandleInertiaRequests::class,
            EnsureActiveUser::class,
            CloseSiteToVisitors::class,
            FinalizeMaxMiniAppResponse::class,
        ]);
        $middleware->api(append: [CloseSiteToVisitors::class]);
        $middleware->append(SeoHeaders::class);

        $middleware->alias([
            'perm' => RequirePermission::class,
            'clinic.owner' => RequireClinicOwner::class,
            'cabinet.ability' => RequireCabinetAbility::class,
        ]);

        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('account.overview'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        Integration::handles($exceptions);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->respond(function (Response $response, Throwable $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson() && ! $request->header('X-Inertia')) {
                return $response;
            }

            if (! app()->environment('local') && in_array($response->getStatusCode(), [403, 404, 419, 429, 500, 503], true)) {
                return Inertia::render('Error', ['status' => $response->getStatusCode(), 'seo' => ['title' => 'Ошибка', 'robots' => 'noindex, nofollow']])
                    ->toResponse($request)
                    ->setStatusCode($response->getStatusCode());
            }

            return $response;
        });
    })->create();
