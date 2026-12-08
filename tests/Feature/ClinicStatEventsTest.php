<?php

namespace Tests\Feature;

use App\Models\City;
use App\Models\Clinic;
use App\Models\ClinicStatEvent;
use App\Models\Organization;
use App\Models\OrganizationStaff;
use App\Models\User;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ClinicStatEventsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
    }

    private function publishedClinic(): Clinic
    {
        return Clinic::create([
            'organization_id' => Organization::create(['name' => 'Stat org', 'status' => 'active'])->id,
            'city_id' => (int) City::query()->value('id'),
            'name' => 'Stat clinic',
            'slug' => 'stat-clinic-'.uniqid(),
            'address' => 'Addr',
            'status' => 'published',
        ]);
    }

    public function test_viewing_published_clinic_records_view_for_normal_browser(): void
    {
        $clinic = $this->publishedClinic();

        $this->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0.0.0')
            ->get(route('clinics.show', $clinic->slug))
            ->assertOk();

        $this->assertDatabaseHas('clinic_stat_events', [
            'clinic_id' => $clinic->id,
            'event' => ClinicStatEvent::VIEW,
        ]);
    }

    public function test_viewing_published_clinic_does_not_record_view_for_bot(): void
    {
        $clinic = $this->publishedClinic();

        $this->withHeader('User-Agent', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)')
            ->get(route('clinics.show', $clinic->slug))
            ->assertOk();

        $this->assertDatabaseMissing('clinic_stat_events', [
            'clinic_id' => $clinic->id,
            'event' => ClinicStatEvent::VIEW,
        ]);
    }

    public function test_api_phone_stat_records_event(): void
    {
        $clinic = $this->publishedClinic();

        $this->postJson('/api/v1/clinics/'.$clinic->id.'/stat', ['event' => 'phone'])
            ->assertOk()
            ->assertJson(['ok' => true]);

        $this->assertDatabaseHas('clinic_stat_events', [
            'clinic_id' => $clinic->id,
            'event' => ClinicStatEvent::PHONE,
        ]);
    }

    public function test_api_invalid_event_returns_422(): void
    {
        $clinic = $this->publishedClinic();

        $this->postJson('/api/v1/clinics/'.$clinic->id.'/stat', ['event' => 'view'])
            ->assertUnprocessable();
    }

    public function test_api_unpublished_clinic_returns_404(): void
    {
        $clinic = Clinic::create([
            'organization_id' => Organization::create(['name' => 'Stat org', 'status' => 'active'])->id,
            'city_id' => (int) City::query()->value('id'),
            'name' => 'Draft clinic',
            'slug' => 'draft-clinic-'.uniqid(),
            'address' => 'Addr',
            'status' => 'draft',
        ]);

        $this->postJson('/api/v1/clinics/'.$clinic->id.'/stat', ['event' => 'phone'])
            ->assertNotFound();
    }

    public function test_logged_in_favorite_add_records_once_and_removal_does_not(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $clinic = $this->publishedClinic();
        $payload = [
            'kind' => 'favorite',
            'entity_type' => 'clinic',
            'entity_id' => $clinic->id,
        ];

        $this->actingAs($user)->post(route('collections.toggle'), $payload);
        $this->assertDatabaseCount('clinic_stat_events', 1);

        $this->actingAs($user)->post(route('collections.toggle'), $payload);
        $this->assertDatabaseCount('clinic_stat_events', 1);
    }

    public function test_cabinet_stats_includes_event_counts(): void
    {
        $owner = User::factory()->create(['role' => 'clinic_owner', 'status' => 'active']);
        $org = Organization::create(['owner_id' => $owner->id, 'name' => 'Stats org']);
        OrganizationStaff::query()->create([
            'organization_id' => $org->id,
            'user_id' => $owner->id,
            'role' => OrganizationStaff::ROLE_OWNER,
            'invited_at' => now(),
        ]);
        $clinic = Clinic::create([
            'organization_id' => $org->id,
            'city_id' => (int) City::query()->value('id'),
            'name' => 'Cabinet stats clinic',
            'slug' => 'cabinet-stats-'.uniqid(),
            'address' => 'Addr',
            'status' => 'published',
        ]);

        ClinicStatEvent::query()->insert([
            [
                'clinic_id' => $clinic->id,
                'event' => ClinicStatEvent::VIEW,
                'created_at' => now(),
            ],
            [
                'clinic_id' => $clinic->id,
                'event' => ClinicStatEvent::VIEW,
                'created_at' => now(),
            ],
            [
                'clinic_id' => $clinic->id,
                'event' => ClinicStatEvent::VIEW,
                'created_at' => now()->subDays(10),
            ],
        ]);

        $this->actingAs($owner)
            ->get('/clinic-cabinet/stats?branch='.$clinic->id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Cabinet/Stats')
                ->where('events.0.key', ClinicStatEvent::VIEW)
                ->where('events.0.today', 2)
                ->where('events.0.total', 3)
                ->where('events_since', now()->subDays(10)->format('d.m.Y')));
    }
}
