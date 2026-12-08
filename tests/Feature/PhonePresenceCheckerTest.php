<?php

namespace Tests\Feature;

use App\Models\City;
use App\Models\Clinic;
use App\Models\OrganizationContact;
use App\Models\ParsedOrganization;
use App\Services\Offers\OutreachRateGuard;
use App\Services\Offers\PhonePresenceChecker;
use App\Services\Parser\ParsedOrganizationImporter;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PhonePresenceCheckerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_mobile_telegram_found_max_not_landline_skipped(): void
    {
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'pai_test']);
        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['max' => [['id' => 'mp1', 'status' => 'authorized']]]),
            'https://parser.test/api/v1/telegram/phone*' => Http::response(['phone' => '+79001234567', 'exists' => true]),
            'https://parser.test/api/v1/max/profiles/mp1/people/phone*' => Http::response(['phone' => '+79001234567', 'exists' => false]),
        ]);

        $clinic = $this->clinicWithPhones('+79001234567', '+78631234567');
        Cache::flush();
        $result = app(PhonePresenceChecker::class)->checkClinic($clinic, ['telegram', 'max']);

        $this->assertTrue(
            OrganizationContact::query()
                ->where('clinic_id', $clinic->id)
                ->where('type', 'telegram')
                ->where('source', 'phone_check')
                ->where('check_status', 'ok')
                ->exists(),
        );
        $this->assertFalse(
            OrganizationContact::query()
                ->where('clinic_id', $clinic->id)
                ->where('type', 'max')
                ->where('source', 'phone_check')
                ->where('check_status', 'ok')
                ->exists(),
        );
        $landline = collect($result['rows'])->first(fn ($r) => str_contains((string) ($r['note'] ?? ''), 'городской'));
        $this->assertNotNull($landline);
    }

    public function test_recheck_skips_fresh_presence(): void
    {
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'pai_test']);
        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['max' => [['id' => 'mp1', 'status' => 'authorized']]]),
            'https://parser.test/api/v1/telegram/phone*' => Http::response(['exists' => true]),
            'https://parser.test/api/v1/max/profiles/mp1/people/phone*' => Http::response(['exists' => false]),
        ]);
        $clinic = $this->clinicWithPhones('+79007654321');
        $phone = OrganizationContact::query()->where('clinic_id', $clinic->id)->where('type', 'phone')->first();
        $phone->update([
            'presence' => [
                'telegram' => ['exists' => true, 'checked_at' => now()->toIso8601String()],
                'max' => ['exists' => false, 'checked_at' => now()->toIso8601String()],
            ],
        ]);
        Cache::flush();
        app(PhonePresenceChecker::class)->checkClinic($clinic, ['telegram', 'max']);
        Http::assertNothingSent();
    }

    public function test_guard_pause_note_on_interval(): void
    {
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'pai_test']);
        Http::fake(['https://parser.test/*' => Http::response([])]);
        $clinic = $this->clinicWithPhones('+79001112233');
        Cache::flush();
        $guard = app(OutreachRateGuard::class);
        $guard->hit('phone_check', 'telegram');
        $result = app(PhonePresenceChecker::class)->checkClinic($clinic);
        $this->assertNotNull($result['pause']);
    }

    private function clinicWithPhones(string ...$numbers): Clinic
    {
        $parsed = ParsedOrganization::factory()->create(['city_id' => (int) City::query()->where('name', 'Краснодар')->value('id')]);
        $clinic = app(ParsedOrganizationImporter::class)->import($parsed, null, false);
        foreach ($numbers as $n) {
            OrganizationContact::query()->create([
                'parsed_organization_id' => $parsed->id,
                'clinic_id' => $clinic->id,
                'type' => 'phone',
                'value' => $n,
            ]);
        }

        return $clinic;
    }
}
