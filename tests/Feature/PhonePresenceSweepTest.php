<?php

namespace Tests\Feature;

use App\Models\City;
use App\Models\Clinic;
use App\Models\OrganizationContact;
use App\Models\ParsedOrganization;
use App\Services\Offers\OutreachRateGuard;
use App\Services\Parser\ParsedOrganizationImporter;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PhonePresenceSweepTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'pai_test']);
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00', 'Europe/Moscow'));
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_max_pause_is_random_between_30_and_40_seconds(): void
    {
        $guard = app(OutreachRateGuard::class);
        foreach (range(1, 5) as $i) {
            Cache::flush();
            $guard->hit('phone_check', 'max');
            $wait = $guard->wait('phone_check', 'max');
            $this->assertGreaterThanOrEqual(30, $wait);
            $this->assertLessThanOrEqual(40, $wait);
        }
    }

    public function test_sweep_checks_mobiles_once_per_number_and_sends_no_messages(): void
    {
        config(['outreach.rate_limits.phone_check.max' => ['min_interval' => 0, 'max_interval' => 0, 'daily' => 100]]);
        $requests = [];
        Http::fake(function ($request) use (&$requests) {
            $requests[] = $request->url();
            if (str_contains($request->url(), '/connections')) {
                return Http::response(['max' => [['id' => 'mp1', 'status' => 'authorized']]]);
            }

            return Http::response(['exists' => str_contains($request->url(), '79001112233')]);
        });
        $first = $this->clinicWithPhones('+79001112233', '+78612223344');
        $second = $this->clinicWithPhones('8 (900) 111-22-33', '+79005556677');

        $this->artisan('outreach:presence-sweep', ['channel' => 'max', '--minutes' => 1])->assertSuccessful();

        $lookups = array_values(array_filter($requests, fn (string $url) => str_contains($url, '/people/phone')));
        $this->assertCount(2, $lookups, 'один и тот же номер у двух клиник проверяется один раз, городской не проверяется');
        $this->assertSame([], array_filter($requests, fn (string $url) => str_contains($url, '/messages')));

        foreach ([$first, $second] as $clinic) {
            $this->assertTrue(OrganizationContact::query()->where('clinic_id', $clinic->id)->where('type', 'max')
                ->where('source', 'phone_check')->where('value', '+79001112233')->where('check_status', 'ok')->exists());
        }
        $other = OrganizationContact::query()->where('clinic_id', $second->id)->where('type', 'phone')->where('value', '+79005556677')->first();
        $this->assertFalse($other->presence['max']['exists']);

        $this->artisan('outreach:presence-report')->assertSuccessful();
    }

    public function test_flood_wait_pauses_the_channel(): void
    {
        config(['outreach.rate_limits.phone_check.telegram' => ['min_interval' => 0, 'max_interval' => 0, 'daily' => 100]]);
        Http::fake(['https://parser.test/api/v1/telegram/phone*' => Http::response(['code' => 'FLOOD_WAIT', 'error' => 'flood', 'retryAfter' => 120], 429)]);
        $this->clinicWithPhones('+79001112233', '+79004445566');

        $this->artisan('outreach:presence-sweep', ['channel' => 'telegram', '--minutes' => 1])->assertSuccessful();

        Http::assertSentCount(1);
        $this->assertGreaterThanOrEqual(900, app(OutreachRateGuard::class)->wait('phone_check', 'telegram'));
    }

    public function test_sweep_sleeps_outside_working_hours(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 23:30', 'Europe/Moscow'));
        Http::fake();
        $this->clinicWithPhones('+79001112233');

        $this->artisan('outreach:presence-sweep', ['channel' => 'max'])->assertSuccessful();

        Http::assertNothingSent();
    }

    private function clinicWithPhones(string ...$numbers): Clinic
    {
        $parsed = ParsedOrganization::factory()->create(['city_id' => (int) City::query()->where('name', 'Краснодар')->value('id')]);
        $clinic = app(ParsedOrganizationImporter::class)->import($parsed, null, false);
        $clinic->forceFill(['status' => 'published', 'phone' => null])->save();
        foreach ($numbers as $n) {
            OrganizationContact::query()->create(['parsed_organization_id' => $parsed->id, 'clinic_id' => $clinic->id, 'type' => 'phone', 'value' => $n]);
        }

        return $clinic;
    }
}
