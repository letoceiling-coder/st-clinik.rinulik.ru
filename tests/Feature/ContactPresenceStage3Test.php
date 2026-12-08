<?php

namespace Tests\Feature;

use App\Models\City;
use App\Models\Clinic;
use App\Models\OrganizationContact;
use App\Models\ParsedOrganization;
use App\Models\StopListEntry;
use App\Services\Offers\ContactAvailability;
use App\Services\Offers\PhonePresenceChecker;
use App\Services\Parser\ParsedOrganizationImporter;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ContactPresenceStage3Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
    }

    public function test_whatsapp_presence_stored_from_numbers_endpoint(): void
    {
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'pai_test']);
        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['accounts' => [['service' => 'telegram', 'status' => 'authorized']], 'max' => [['id' => 'mp1', 'status' => 'authorized']]]),
            'https://parser.test/api/v1/whatsapp/profiles' => Http::response(['profiles' => [['id' => 'wa1', 'status' => 'authorized', 'connected' => true]]]),
            'https://parser.test/api/v1/telegram/phone*' => Http::response(['exists' => false]),
            'https://parser.test/api/v1/whatsapp/profiles/wa1/numbers*' => Http::response(['results' => [['phone' => '+79001230001', 'exists' => true, 'jid' => 'x@s.whatsapp.net']]]),
            'https://parser.test/api/v1/max/profiles/mp1/people/phone*' => Http::response(['exists' => false]),
        ]);

        $clinic = $this->clinicWithPhone('+79001230001');
        Cache::flush();
        app(PhonePresenceChecker::class)->checkClinic($clinic, ['whatsapp']);

        $phone = OrganizationContact::query()->where('clinic_id', $clinic->id)->where('type', 'phone')->first();
        $this->assertTrue(($phone->presence['whatsapp']['exists'] ?? false) === true);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/whatsapp/profiles/wa1/numbers'));
    }

    public function test_whatsapp_not_connected_skips_numbers_request(): void
    {
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'pai_test']);
        Http::fake([
            'https://parser.test/api/v1/whatsapp/profiles' => Http::response(['profiles' => [['id' => 'wa1', 'status' => 'authorized', 'connected' => false]]]),
        ]);

        $clinic = $this->clinicWithPhone('+79001230002');
        Cache::flush();
        $result = app(PhonePresenceChecker::class)->checkClinic($clinic, ['whatsapp']);

        $this->assertNull($result['rows'][0]['whatsapp']);
        $this->assertSame('WhatsApp не подключён', $result['rows'][0]['note']);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/numbers'));
    }

    public function test_contact_availability_aggregates_and_respects_do_not_contact(): void
    {
        $clinic = $this->clinicWithPhone('+79005556677');
        $phone = OrganizationContact::query()->where('clinic_id', $clinic->id)->where('type', 'phone')->first();
        $phone->update([
            'presence' => [
                'telegram' => ['exists' => true, 'checked_at' => now()->toIso8601String()],
                'whatsapp' => ['exists' => false, 'checked_at' => now()->toIso8601String()],
            ],
        ]);
        OrganizationContact::query()->create([
            'clinic_id' => $clinic->id,
            'parsed_organization_id' => $phone->parsed_organization_id,
            'type' => 'email',
            'value' => 'boss@clinic.test',
            'check_status' => 'ok',
            'checked_at' => now(),
        ]);
        OrganizationContact::query()->create([
            'clinic_id' => $clinic->id,
            'parsed_organization_id' => $phone->parsed_organization_id,
            'type' => 'telegram',
            'value' => '@hidden',
            'check_status' => 'ok',
            'checked_at' => now(),
            'do_not_contact' => true,
        ]);

        $availability = app(ContactAvailability::class)->forClinic($clinic);
        $this->assertTrue($availability['telegram']);
        $this->assertFalse($availability['whatsapp']);
        $this->assertTrue($availability['email']);
        $this->assertNotNull($availability['checked_at']);
    }

    public function test_check_contacts_command_respects_limit_city_and_never_sends_messages(): void
    {
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'pai_test']);
        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['accounts' => [['service' => 'telegram', 'status' => 'authorized']], 'max' => [['id' => 'mp1', 'status' => 'authorized']]]),
            'https://parser.test/api/v1/whatsapp/profiles' => Http::response(['profiles' => []]),
            'https://parser.test/api/v1/telegram/phone*' => Http::response(['exists' => false]),
            'https://parser.test/api/v1/max/profiles/mp1/people/phone*' => Http::response(['exists' => false]),
            'https://parser.test/api/v1/telegram/resolve*' => Http::response(['peer' => ['type' => 'user']]),
        ]);

        $city = City::query()->where('name', 'Краснодар')->first();
        $clinicA = $this->publishedClinicInCity($city->id, '+79001110001');
        $otherCity = City::query()->where('id', '!=', $city->id)->value('id');
        $this->publishedClinicInCity((int) $otherCity, '+79001110002');

        Cache::flush();
        Artisan::call('outreach:check-contacts', [
            '--city' => [$city->slug],
            '--limit' => 1,
            '--channels' => 'telegram,max',
        ]);

        $this->assertStringContainsString((string) $clinicA->id, Artisan::output());
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/messages'));
    }

    public function test_stop_list_excludes_contact_from_availability(): void
    {
        $clinic = $this->clinicWithPhone('+79007778899');
        $phone = OrganizationContact::query()->where('clinic_id', $clinic->id)->where('type', 'phone')->first();
        $phone->update([
            'presence' => ['telegram' => ['exists' => true, 'checked_at' => now()->toIso8601String()]],
        ]);
        StopListEntry::add('phone', '+79007778899', 'manual');

        $availability = app(ContactAvailability::class)->forClinic($clinic);
        $this->assertNull($availability['telegram']);
    }

    private function clinicWithPhone(string $phone): Clinic
    {
        $parsed = ParsedOrganization::factory()->create([
            'city_id' => (int) City::query()->where('name', 'Краснодар')->value('id'),
        ]);
        $clinic = app(ParsedOrganizationImporter::class)->import($parsed, null, false);
        OrganizationContact::query()->create([
            'parsed_organization_id' => $parsed->id,
            'clinic_id' => $clinic->id,
            'type' => 'phone',
            'value' => $phone,
        ]);

        return $clinic;
    }

    private function publishedClinicInCity(int $cityId, string $phone): Clinic
    {
        $parsed = ParsedOrganization::factory()->create(['city_id' => $cityId]);
        $clinic = app(ParsedOrganizationImporter::class)->import($parsed, null, false);
        $clinic->update(['status' => 'published']);
        OrganizationContact::query()->create([
            'parsed_organization_id' => $parsed->id,
            'clinic_id' => $clinic->id,
            'type' => 'phone',
            'value' => $phone,
        ]);
        OrganizationContact::query()->create([
            'parsed_organization_id' => $parsed->id,
            'clinic_id' => $clinic->id,
            'type' => 'telegram',
            'value' => '@cmdclinic'.$clinic->id,
        ]);

        return $clinic->fresh();
    }
}
