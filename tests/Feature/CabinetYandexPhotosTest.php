<?php

namespace Tests\Feature;

use App\Models\City;
use App\Models\Clinic;
use App\Models\ClinicPhoto;
use App\Models\Organization;
use App\Models\ParsedOrganization;
use App\Models\User;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CabinetYandexPhotosTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
        Storage::fake('public');
    }

    public function test_foreign_yandex_key_is_rejected(): void
    {
        [$owner, $clinic] = $this->clinicOwner();
        $other = Clinic::create([
            'organization_id' => $clinic->organization_id,
            'city_id' => $clinic->city_id,
            'name' => 'Other branch',
            'slug' => 'other-branch-'.uniqid(),
            'address' => 'other',
            'status' => 'published',
        ]);
        $foreign = ClinicPhoto::query()->create([
            'clinic_id' => $other->id,
            'path' => 'clinic-photos/'.$other->id.'/y.jpg',
            'source' => 'yandex',
            'kind' => 'interior',
            'status' => 'approved',
        ]);

        $this->actingAs($owner)
            ->post('/clinic-cabinet/photos/yandex?branch='.$clinic->id, ['key' => 'photo:'.$foreign->id])
            ->assertSessionHasErrors('key');
    }

    public function test_own_yandex_url_creates_pending_upload(): void
    {
        [$owner, $clinic] = $this->clinicOwner();
        $url = 'https://avatars.mds.yandex.net/get-altay/99/photo/orig';
        ParsedOrganization::factory()->create([
            'external_id' => 'cab-900',
            'city_id' => $clinic->city_id,
            'status' => 'imported',
            'clinic_id' => $clinic->id,
            'raw' => [
                'externalId' => 'cab-900',
                'name' => $clinic->name,
                'city' => 'Краснодар',
                'photoUrls' => [$url],
            ],
        ]);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAAD0lEQVR42mP8/x8AAwMCAO+X2Z4AAAAASUVORK5CYII=', true);
        Http::fake([$url => Http::response($png, 200, ['Content-Type' => 'image/png'])]);

        $this->actingAs($owner)
            ->post('/clinic-cabinet/photos/yandex?branch='.$clinic->id, ['key' => 'url:'.sha1($url)])
            ->assertRedirect()
            ->assertSessionHas('success');

        $photo = ClinicPhoto::query()->where('clinic_id', $clinic->id)->where('source', 'upload')->first();
        $this->assertNotNull($photo);
        $this->assertSame('pending', $photo->status);
        $this->assertSame($url, $photo->source_url);
        Storage::disk('public')->assertExists($photo->path);
    }

    /** @return array{0: User, 1: Clinic} */
    private function clinicOwner(): array
    {
        $owner = User::factory()->create();
        $owner->forceFill(['role' => 'clinic_owner', 'status' => 'active'])->save();
        $org = Organization::create(['owner_id' => $owner->id, 'name' => 'Org']);
        $city = City::query()->firstOrFail();
        $clinic = Clinic::create([
            'organization_id' => $org->id,
            'city_id' => $city->id,
            'name' => 'Cabinet Clinic',
            'slug' => 'cabinet-clinic-'.uniqid(),
            'address' => 'ул. Кабинетная, 1',
            'status' => 'published',
        ]);

        return [$owner, $clinic];
    }
}
