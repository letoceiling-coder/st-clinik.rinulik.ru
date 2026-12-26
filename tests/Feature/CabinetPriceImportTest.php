<?php

namespace Tests\Feature;

use App\Models\City;
use App\Models\Clinic;
use App\Models\ClinicService;
use App\Models\Organization;
use App\Models\Service;
use App\Models\User;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class CabinetPriceImportTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Clinic $clinic;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);

        $this->owner = User::factory()->create(['role' => 'clinic_owner', 'status' => 'active']);
        $organization = Organization::create(['owner_id' => $this->owner->id, 'name' => 'Price org']);
        $this->clinic = Clinic::create([
            'organization_id' => $organization->id,
            'city_id' => City::query()->firstOrFail()->id,
            'name' => 'Price clinic',
            'slug' => 'price-clinic',
            'address' => 'Test',
            'status' => 'published',
        ]);
    }

    public function test_exported_price_list_can_be_uploaded_back(): void
    {
        ClinicService::create([
            'clinic_id' => $this->clinic->id,
            'service_id' => Service::query()->firstOrFail()->id,
            'price_from' => 1500,
        ]);
        $content = $this->actingAs($this->owner)->get('/clinic-cabinet/prices/export')->assertOk()->streamedContent();

        $this->actingAs($this->owner)
            ->post('/clinic-cabinet/prices/import', ['file' => UploadedFile::fake()->createWithContent('price.xlsx', $content)])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('import_report', fn (array $report) => $report['updated'] === 1 && $report['skipped'] === 0 && $report['errors'] === []);
    }

    public function test_broken_and_foreign_files_are_rejected_without_server_error(): void
    {
        $this->actingAs($this->owner)
            ->post('/clinic-cabinet/prices/import', ['file' => UploadedFile::fake()->createWithContent('price.xlsx', 'not a zip')])
            ->assertRedirect()
            ->assertSessionHas('import_report', fn (array $report) => $report['created'] === 0 && count($report['errors']) === 1);

        $this->actingAs($this->owner)
            ->post('/clinic-cabinet/prices/import', ['file' => UploadedFile::fake()->createWithContent('price.csv', 'a;b')])
            ->assertSessionHasErrors('file');
    }
}
