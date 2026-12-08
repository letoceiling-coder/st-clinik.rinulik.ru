<?php

namespace App\Http\Controllers;

use App\Models\City;
use App\Repositories\Contracts\CatalogRepository;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cookie;

class CityController extends Controller
{
    /** Переключение города: ставит cookie и, на городских страницах, подменяет сегмент города. */
    public function switch(City $city, CatalogRepository $catalog): RedirectResponse
    {
        if (! City::query()->active()->whereKey($city->id)->exists()) {
            abort(404);
        }

        $previous = parse_url((string) url()->previous(), PHP_URL_PATH) ?: '/';
        $segments = array_values(array_filter(explode('/', $previous)));

        if ($segments && $catalog->city($segments[0])) {
            $section = in_array($segments[1] ?? '', ['clinics', 'doctors', 'directions', 'prices', 'reviews'], true) ? $segments[1] : 'clinics';
            $target = '/'.$city->slug.'/'.$section;
        } else {
            $target = $previous === '' ? '/' : $previous;
        }

        return $this->redirectWithCityCookies($target, $city);
    }

    /** Подтверждение города при первом визите (без смены URL, если город уже совпадает). */
    public function confirm(City $city): RedirectResponse
    {
        if (! City::query()->active()->whereKey($city->id)->exists()) {
            abort(404);
        }

        $previous = parse_url((string) url()->previous(), PHP_URL_PATH) ?: '/';

        return $this->redirectWithCityCookies($previous === '' ? '/' : $previous, $city);
    }

    private function redirectWithCityCookies(string $target, City $city): RedirectResponse
    {
        // Cookie на редиректе браузер иногда не успевает приложить к следующему запросу.
        // Сессия уже есть у этого запроса, поэтому выбор читается и со старой cookie.
        session(['selected_city' => $city->slug]);

        return redirect($target)
            ->withCookie(Cookie::make('city', $city->slug, 60 * 24 * 365, '/', null, null, false))
            ->withCookie(Cookie::make('city_confirmed', '1', 60 * 24 * 365, '/', null, null, false));
    }
}
