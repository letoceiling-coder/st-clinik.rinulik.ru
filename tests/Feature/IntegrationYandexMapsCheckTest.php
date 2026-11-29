<?php

namespace Tests\Feature;

use App\Models\IntegrationSetting;
use App\Services\Clinics\AddressGeocoder;
use App\Services\Integrations\IntegrationChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IntegrationYandexMapsCheckTest extends TestCase
{
    use RefreshDatabase;

    public function test_maps_check_uses_geocoder_v1(): void
    {
        $this->storeMapsKey('test-maps-key');
        Http::fake([
            'geocode-maps.yandex.ru/*' => Http::response(['response' => ['GeoObjectCollection' => ['featureMember' => [
                ['GeoObject' => ['Point' => ['pos' => '38.976 45.035']]],
            ]]]]),
        ]);

        $result = app(IntegrationChecker::class)->check('yandex_maps');

        $this->assertTrue($result->ok, $result->message);
        Http::assertSent(function ($request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_starts_with($request->url(), 'https://geocode-maps.yandex.ru/v1/')
                && ($query['lang'] ?? null) === 'ru_RU'
                && ($query['apikey'] ?? null) === 'test-maps-key'
                && $request->hasHeader('Referer');
        });
    }

    public function test_maps_check_explains_a_key_yandex_has_not_activated(): void
    {
        $this->storeMapsKey('test-maps-key');
        Http::fake([
            'geocode-maps.yandex.ru/*' => Http::response([
                'statusCode' => 403,
                'error' => 'Forbidden',
                'message' => 'Invalid api key',
            ], 403),
        ]);

        $result = app(IntegrationChecker::class)->check('yandex_maps');

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('15 минут', $result->message);
    }

    public function test_address_geocoder_reads_v1_coordinates(): void
    {
        config([
            'services.yandex.maps_api_key' => 'test-maps-key',
            'app.url' => 'https://mirklinik.ru',
        ]);
        Http::fake([
            'geocode-maps.yandex.ru/*' => Http::response(['response' => ['GeoObjectCollection' => ['featureMember' => [
                ['GeoObject' => ['Point' => ['pos' => '38.976 45.035']]],
            ]]]]),
        ]);

        $point = app(AddressGeocoder::class)->geocode('Краснодар');

        $this->assertSame(['lat' => 45.035, 'lng' => 38.976], $point);
        Http::assertSent(fn ($request): bool => str_starts_with($request->url(), 'https://geocode-maps.yandex.ru/v1/'));
    }

    private function storeMapsKey(string $key): void
    {
        IntegrationSetting::query()->create([
            'group' => 'yandex_maps',
            'key' => 'api_key',
            'value' => Crypt::encryptString($key),
        ]);
        Cache::forget('integration_settings.v1');
    }
}
