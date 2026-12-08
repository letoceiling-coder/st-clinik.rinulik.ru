<?php

namespace Tests\Feature;

use App\Models\City;
use App\Models\Clinic;
use App\Models\ClinicService;
use App\Models\Doctor;
use App\Models\Organization;
use App\Models\OrganizationStaff;
use App\Models\Service;
use App\Models\User;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ClinicPublicDataTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
        config(['site.closed' => false]);
        $this->withoutVite();
    }

    public function test_restricted_published_clinic_hides_contacts_and_doctors_but_keeps_prices(): void
    {
        $clinic = $this->ownerlessPublishedClinic();
        $service = Service::query()->firstOrFail();
        ClinicService::query()->create(['clinic_id' => $clinic->id, 'service_id' => $service->id, 'price_from' => 3200]);
        Doctor::query()->create([
            'clinic_id' => $clinic->id,
            'name' => 'Иванов',
            'slug' => 'ivanov-restricted',
            'position' => 'Терапевт',
            'status' => 'published',
            'art_seed' => 1,
        ]);

        $this->get('/clinics/'.$clinic->slug)->assertInertia(fn (Assert $page) => $page
            ->where('clinic.public_data_restricted', true)
            ->where('clinic.phone', null)
            ->where('clinic.email', null)
            ->where('clinic.website', null)
            ->where('clinic.description', null)
            ->where('clinic.doctors', [])
            ->where('clinic.top_services', fn ($items) => count($items) > 0));
    }

    public function test_consented_clinic_shows_public_profile_fields(): void
    {
        $clinic = $this->ownerlessPublishedClinic([
            'public_data_consent_at' => now(),
            'email' => 'info@clinic.test',
            'website' => 'https://clinic.test',
            'description' => 'Полное описание',
        ]);

        $this->get('/clinics/'.$clinic->slug)->assertInertia(fn (Assert $page) => $page
            ->where('clinic.public_data_restricted', false)
            ->where('clinic.phone', '+7 (900) 111-22-33')
            ->where('clinic.email', 'info@clinic.test')
            ->where('clinic.website', 'https://clinic.test')
            ->where('clinic.description', 'Полное описание'));
    }

    public function test_api_clinic_detail_hides_phone_for_restricted(): void
    {
        $clinic = $this->ownerlessPublishedClinic();

        $this->getJson('/api/v1/clinics/'.$clinic->slug)
            ->assertOk()
            ->assertJsonPath('data.phone', null)
            ->assertJsonPath('data.public_data_restricted', true);
    }

    public function test_doctor_page_of_restricted_clinic_returns_not_found(): void
    {
        $clinic = $this->ownerlessPublishedClinic();
        $doctor = Doctor::query()->create([
            'clinic_id' => $clinic->id,
            'name' => 'Петров',
            'slug' => 'petrov-restricted',
            'position' => 'Хирург',
            'status' => 'published',
            'art_seed' => 2,
        ]);

        $this->get('/doctors/'.$doctor->slug)->assertNotFound();
    }

    public function test_admin_can_grant_consent_and_it_is_audited(): void
    {
        $clinic = $this->ownerlessPublishedClinic();
        $admin = $this->superadmin();

        $this->actingAs($admin)->post('/admin/clinics/'.$clinic->id.'/public-data-consent')
            ->assertSessionHas('success');

        $this->assertNotNull($clinic->fresh()->public_data_consent_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'clinic.public_data_consent',
            'subject_type' => 'Clinic',
            'subject_id' => $clinic->id,
        ]);
    }

    public function test_owner_branch_creation_sets_public_data_consent(): void
    {
        $owner = User::factory()->create([
            'status' => 'active',
            'role' => 'clinic_owner',
            'email_verified_at' => now(),
        ]);
        $organization = Organization::create(['owner_id' => $owner->id, 'name' => 'Сеть владельца', 'status' => 'active']);
        OrganizationStaff::query()->create([
            'organization_id' => $organization->id,
            'user_id' => $owner->id,
            'role' => OrganizationStaff::ROLE_OWNER,
        ]);

        $this->actingAs($owner)->post(route('cabinet.branches.store'), [
            'name' => 'Новый филиал согласия',
            'city_id' => (int) City::query()->value('id'),
            'address' => 'ул. Согласия, 1',
            'phone' => '+7 (900) 222-33-44',
            'not_duplicate' => true,
        ])->assertRedirect(route('cabinet.branches'));

        $clinic = Clinic::query()->where('name', 'Новый филиал согласия')->firstOrFail();
        $this->assertNotNull($clinic->public_data_consent_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.public_data_consent', 'subject_id' => $clinic->id]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function ownerlessPublishedClinic(array $extra = []): Clinic
    {
        $organization = Organization::create(['owner_id' => null, 'name' => 'Парсер', 'status' => 'active']);

        return Clinic::create(array_merge([
            'organization_id' => $organization->id,
            'city_id' => (int) City::query()->value('id'),
            'name' => 'Клиника без согласия',
            'slug' => 'no-consent-'.uniqid(),
            'address' => 'ул. Открытая, 1',
            'phone' => '+7 (900) 111-22-33',
            'status' => 'published',
            'public_data_consent_at' => null,
        ], $extra));
    }

    private function superadmin(): User
    {
        $admin = User::factory()->create(['status' => 'active']);
        $admin->forceFill(['role' => 'superadmin'])->save();

        return $admin;
    }
}
