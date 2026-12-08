<?php

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\ClinicPhoto;
use App\Models\Organization;
use App\Repositories\Contracts\CatalogRepository;
use App\Services\ClinicPhotos\ClinicPhotoPool;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ClinicPhotoPoolTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
    }

    public function test_assign_copies_donor_generated_rows(): void
    {
        $donor = $this->donorClinic();
        $target = $this->emptyClinic();

        $copied = app(ClinicPhotoPool::class)->assign($target);

        $this->assertSame(3, $copied);
        $rows = ClinicPhoto::query()->where('clinic_id', $target->id)->where('source', 'generated')->get();
        $this->assertCount(3, $rows);
        $donorPath = ClinicPhoto::query()->where('clinic_id', $donor->id)->value('path');
        $this->assertSame($donorPath, $rows->first()->path);
        $this->assertSame('light', $target->fresh()->photo_style);
    }

    public function test_assign_skips_clinic_with_approved_upload(): void
    {
        $this->donorClinic();
        $target = $this->emptyClinic();
        ClinicPhoto::query()->create([
            'clinic_id' => $target->id,
            'path' => 'clinic-photos/'.$target->id.'/own.jpg',
            'source' => 'upload',
            'kind' => 'exterior',
            'status' => 'approved',
        ]);

        $this->assertSame(0, app(ClinicPhotoPool::class)->assign($target));
        $this->assertSame(1, ClinicPhoto::query()->where('clinic_id', $target->id)->count());
    }

    public function test_deleting_pooled_photo_keeps_file_while_other_row_references_path(): void
    {
        Storage::fake('public');
        $shared = 'pool/shared/frame.webp';
        Storage::disk('public')->put($shared, 'img');

        $donor = $this->donorClinic();
        $borrower = $this->emptyClinic();
        $donorPhoto = ClinicPhoto::query()->where('clinic_id', $donor->id)->firstOrFail();
        $borrowed = ClinicPhoto::query()->create([
            'clinic_id' => $borrower->id,
            'path' => $shared,
            'thumb_path' => null,
            'source' => 'generated',
            'style' => 'light',
            'kind' => 'interior',
            'status' => 'approved',
        ]);
        $donorPhoto->update(['path' => $shared]);

        $borrowed->deleteStoredFile();
        $borrowed->delete();

        Storage::disk('public')->assertExists($shared);
    }

    private function donorClinic(): Clinic
    {
        $cityId = app(CatalogRepository::class)->defaultCity()->id;
        $org = Organization::create(['name' => 'Donor', 'status' => 'active']);
        $clinic = Clinic::create([
            'organization_id' => $org->id,
            'city_id' => $cityId,
            'name' => 'Donor',
            'slug' => 'donor-'.uniqid(),
            'address' => 'a',
            'status' => 'published',
        ]);
        foreach (array_keys(config('clinic-photos.styles', [])) as $i => $style) {
            ClinicPhoto::query()->create([
                'clinic_id' => $clinic->id,
                'kind' => 'interior',
                'path' => "pool/{$clinic->id}/{$style}.webp",
                'thumb_path' => "pool/{$clinic->id}/{$style}-t.webp",
                'source' => 'generated',
                'style' => $style,
                'status' => 'approved',
                'sort' => ($i + 1) * 10,
                'art_seed' => 10 + $i,
            ]);
        }

        return $clinic;
    }

    private function emptyClinic(): Clinic
    {
        $cityId = app(CatalogRepository::class)->defaultCity()->id;
        $org = Organization::create(['name' => 'Target', 'status' => 'active']);

        return Clinic::create([
            'organization_id' => $org->id,
            'city_id' => $cityId,
            'name' => 'Target',
            'slug' => 'target-'.uniqid(),
            'address' => 'b',
            'yandex_org_id' => 'y'.uniqid(),
            'status' => 'draft',
        ]);
    }
}
