<?php

namespace App\Http\Middleware;

use App\Models\City;
use App\Repositories\Contracts\CatalogRepository;
use App\Services\CityGeolocationService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Cookie as SetCookie;
use Symfony\Component\HttpFoundation\Response;

/** Определяет текущий город: из URL, затем из только что выбранного в сессии, затем из cookie. */
class SetCurrentCity
{
    public function __construct(
        private readonly CatalogRepository $catalog,
        private readonly CityGeolocationService $geo,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $routeCity = $request->route('city');
        $explicitCity = $routeCity instanceof City && ! $request->routeIs('city.switch', 'city.confirm');
        if ($explicitCity && $request->hasSession()) {
            $request->session()->forget('selected_city');
        }

        $city = $explicitCity ? $routeCity : null;
        $picked = $explicitCity ? null : $this->selectedCity($request);

        if (! $city && $picked) {
            $city = $picked;
        }
        if (! $city && ($slug = $request->cookie('city'))) {
            $city = $this->catalog->city((string) $slug);
        }
        if (! $city && $request->user()?->city_id) {
            $city = $this->catalog->cities()->firstWhere('id', $request->user()->city_id);
        }
        if (! $city && ! $request->hasCookie('city') && ! $picked) {
            $city = $this->geo->detectFromIp($request->ip());
        }
        $city ??= $this->catalog->defaultCity();

        app()->instance('currentCity', $city);
        $response = $next($request);

        if ($request->routeIs('city.switch', 'city.confirm')) {
            return $response;
        }

        if ($routeCity instanceof City && $request->cookie('city') !== $city->slug) {
            $response->headers->setCookie($this->cityCookie($city->slug));
        }

        if ($picked && $request->cookie('city') !== $city->slug) {
            $response->headers->setCookie($this->cityCookie($city->slug));
            $response->headers->setCookie($this->confirmedCookie());
        }

        if ($request->hasSession() && $request->cookie('city') === $city->slug) {
            $request->session()->forget('selected_city');
        }

        return $response;
    }

    private function selectedCity(Request $request): ?City
    {
        if (! $request->hasSession()) {
            return null;
        }

        $slug = $request->session()->get('selected_city');
        if (! is_string($slug) || $slug === '') {
            return null;
        }

        $city = $this->catalog->city($slug);
        if (! $city) {
            $request->session()->forget('selected_city');
        }

        return $city;
    }

    private function cityCookie(string $slug): SetCookie
    {
        return Cookie::make('city', $slug, 60 * 24 * 365, '/', null, null, false);
    }

    private function confirmedCookie(): SetCookie
    {
        return Cookie::make('city_confirmed', '1', 60 * 24 * 365, '/', null, null, false);
    }
}
