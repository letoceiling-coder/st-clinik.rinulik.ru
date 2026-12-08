<?php

namespace Tests\Feature\Admin;

use App\Models\City;
use App\Models\Clinic;
use App\Models\Organization;
use App\Models\Region;
use App\Models\User;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DictionaryToggleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
    }

    public function test_toggling_city_is_active_flips_value(): void
    {
        $city = City::query()->where('is_active', true)->firstOrFail();
        $admin = $this->superadmin();

        $this->actingAs($admin)
            ->patch("/admin/dictionaries/cities/{$city->id}/toggle", ['field' => 'is_active'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertFalse($city->refresh()->is_active);

        $this->actingAs($admin)
            ->patch("/admin/dictionaries/cities/{$city->id}/toggle", ['field' => 'is_active'])
            ->assertSessionHas('success');

        $this->assertTrue($city->refresh()->is_active);
    }

    public function test_toggle_rejects_field_not_in_resource_toggles(): void
    {
        $city = City::query()->firstOrFail();

        $this->actingAs($this->superadmin())
            ->patch("/admin/dictionaries/cities/{$city->id}/toggle", ['field' => 'name'])
            ->assertSessionHasErrors('field');
    }

    public function test_inactive_region_hides_city_from_visible_in_catalog(): void
    {
        $region = Region::query()->create([
            'name' => 'Тестовый регион',
            'slug' => 'test-region-toggle',
            'is_active' => true,
            'sort' => 900,
        ]);

        $city = City::query()->create([
            'name' => 'Город тест-тоггл',
            'slug' => 'gorod-test-toggle',
            'region_id' => $region->id,
            'region' => $region->name,
            'is_active' => true,
            'sort' => 900,
        ]);

        $org = Organization::create(['name' => 'Org toggle test']);
        foreach (['a', 'b'] as $suffix) {
            Clinic::create([
                'organization_id' => $org->id,
                'city_id' => $city->id,
                'name' => "Клиника {$suffix}",
                'slug' => "toggle-clinic-{$suffix}",
                'address' => 'ул. Тест, 1',
                'status' => 'published',
            ]);
        }

        $this->assertTrue(
            City::query()->visibleInCatalog()->whereKey($city->id)->exists()
        );

        $region->update(['is_active' => false]);

        $this->assertFalse(
            City::query()->visibleInCatalog()->whereKey($city->id)->exists()
        );
    }

    public function test_city_switch_returns_404_when_city_not_active_for_visitors(): void
    {
        $region = Region::query()->create([
            'name' => 'Выключенный регион',
            'slug' => 'inactive-region-switch',
            'is_active' => false,
            'sort' => 901,
        ]);

        $city = City::query()->create([
            'name' => 'Скрытый город',
            'slug' => 'hidden-city-switch',
            'region_id' => $region->id,
            'region' => $region->name,
            'is_active' => true,
            'sort' => 901,
        ]);

        $this->from('/')->post("/city/{$city->slug}")->assertNotFound();
    }

    private function superadmin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['role' => 'superadmin', 'status' => 'active'])->save();

        return $admin;
    }
}
