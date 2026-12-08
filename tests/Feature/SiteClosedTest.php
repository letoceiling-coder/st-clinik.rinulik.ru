<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SiteClosedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(FoundationSeeder::class);
        config(['site.closed' => true]);
    }

    public function test_visitor_sees_the_stub_instead_of_the_site(): void
    {
        foreach (['/', '/search', '/register', '/favorites'] as $url) {
            $this->get($url)
                ->assertStatus(503)
                ->assertSee('Сайт в разработке');
        }

        $this->postJson('/leads', [])->assertStatus(503);
        $this->getJson('/api/v1/clinics')->assertStatus(503);
    }

    public function test_login_documents_and_service_routes_stay_open(): void
    {
        foreach (['/login', '/privacy', '/privacy-request', '/robots.txt', '/up'] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_signed_in_patient_still_sees_the_stub(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $user->forceFill(['role' => 'user'])->save();

        $this->actingAs($user)->get('/')
            ->assertStatus(503)
            ->assertSee('Выйти из аккаунта');
    }

    public function test_administrator_sees_the_whole_site(): void
    {
        $admin = User::factory()->create(['status' => 'active']);
        $admin->forceFill(['role' => 'superadmin'])->save();

        $this->actingAs($admin)->get('/')->assertOk();
        $this->actingAs($admin)->getJson('/api/v1/clinics')->assertOk();
    }

    public function test_preview_account_sees_the_whole_site(): void
    {
        config(['site.preview_emails' => ['tester@example.com']]);
        $tester = User::factory()->create(['status' => 'active', 'email' => 'Tester@example.com']);
        $tester->forceFill(['role' => 'clinic_owner'])->save();
        $other = User::factory()->create(['status' => 'active', 'email' => 'other@example.com']);
        $other->forceFill(['role' => 'clinic_owner'])->save();

        $this->actingAs($tester)->get('/')->assertOk();
        $this->actingAs($other)->get('/')->assertStatus(503);
    }

    public function test_clinic_connect_path_stays_open_for_visitors(): void
    {
        $token = str_repeat('a', 43);
        foreach (['/o/AbCdEf1234', '/o/AbCdEf1234/stop', "/offer/{$token}", "/offer/{$token}/claim", "/demo/{$token}", '/register/clinic', '/auth/max/status/abc', '/clinic-cabinet'] as $url) {
            $this->assertNotSame(503, $this->get($url)->getStatusCode(), $url);
        }

        $this->get('/register/clinic')->assertOk();
    }

    public function test_clinic_owner_gets_profile_but_not_the_rest_of_the_site(): void
    {
        $owner = User::factory()->create(['status' => 'active']);
        $owner->forceFill(['role' => 'clinic_owner'])->save();

        $this->actingAs($owner)->get('/account/profile')->assertOk();
        $this->actingAs($owner)->get('/account/leads')->assertStatus(503);
        $this->actingAs($owner)->get('/')->assertStatus(503);

        $patient = User::factory()->create(['status' => 'active']);
        $patient->forceFill(['role' => 'user'])->save();
        $this->actingAs($patient)->get('/account/profile')->assertStatus(503);
    }

    public function test_inertia_requests_get_a_full_reload_instead_of_a_modal(): void
    {
        $this->post('/city/moskva', [], ['X-Inertia' => 'true'])
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', url('/'));
    }

    public function test_unknown_address_shows_the_stub_or_a_full_error_page(): void
    {
        $this->get('/no-such-page')->assertStatus(503)->assertSee('Сайт в разработке');

        config(['site.closed' => false]);

        $this->get('/no-such-page')->assertNotFound();
    }

    public function test_open_site_is_unaffected(): void
    {
        config(['site.closed' => false]);

        $this->get('/')->assertOk();
    }
}
