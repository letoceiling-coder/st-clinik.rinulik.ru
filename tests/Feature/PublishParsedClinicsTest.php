<?php

namespace Tests\Feature;

use App\Models\City;
use App\Models\Clinic;
use App\Models\ClinicPhoto;
use App\Models\Organization;
use App\Models\ParsedOrganization;
use App\Repositories\Contracts\CatalogRepository;
use App\Services\Parser\ParsedOrganizationStore;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublishParsedClinicsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
        config([
            'services.parser_ai.base_url' => 'https://parser.test',
            'services.parser_ai.api_key' => 'pai_test',
        ]);
        $this->seedPhotoDonor();
    }

    public function test_command_imports_publishes_parser_clinics_and_assigns_photos(): void
    {
        $item = $this->parserItem('9101', 'Новая из парсера', '+78612009101');
        app(ParsedOrganizationStore::class)->upsert([$item]);
        $parsed = ParsedOrganization::query()->where('external_id', '9101')->firstOrFail();

        $this->artisan('clinics:publish-parsed')->assertSuccessful();

        $parsed->refresh();
        $clinic = Clinic::query()->findOrFail($parsed->clinic_id);
        $this->assertSame('published', $clinic->status);
        $this->assertGreaterThan(0, ClinicPhoto::query()->where('clinic_id', $clinic->id)->where('source', 'generated')->count());
    }

    public function test_command_does_not_publish_hidden_parser_clinic(): void
    {
        $cityId = City::query()->where('name', 'Краснодар')->value('id');
        $org = Organization::create(['owner_id' => null, 'name' => 'Hidden Org']);
        $hidden = Clinic::create([
            'organization_id' => $org->id,
            'city_id' => $cityId,
            'name' => 'Скрытая',
            'slug' => 'hidden-parser-'.uniqid(),
            'address' => 'ул. Скрытая, 1',
            'yandex_org_id' => 'hidden-77',
            'status' => 'hidden',
        ]);

        $this->artisan('clinics:publish-parsed', ['--skip-import' => true])->assertSuccessful();

        $this->assertSame('hidden', $hidden->fresh()->status);
    }

    private function seedPhotoDonor(): void
    {
        $cityId = City::query()->where('name', 'Краснодар')->value('id')
            ?? app(CatalogRepository::class)->defaultCity()->id;
        $org = Organization::create(['owner_id' => null, 'name' => 'Pool Donor']);
        $donor = Clinic::create([
            'organization_id' => $org->id,
            'city_id' => $cityId,
            'name' => 'Pool Donor Clinic',
            'slug' => 'pool-donor-'.uniqid(),
            'address' => 'ул. Пул, 1',
            'status' => 'published',
        ]);
        foreach (array_keys(config('clinic-photos.styles', [])) as $style) {
            ClinicPhoto::query()->create([
                'clinic_id' => $donor->id,
                'kind' => 'interior',
                'path' => "pool/{$donor->id}/{$style}.webp",
                'source' => 'generated',
                'style' => $style,
                'status' => 'approved',
            ]);
        }
    }

    /** @return array<string, mixed> */
    private function parserItem(string $id, string $name, string $phone): array
    {
        return [
            'id' => 'uuid-'.$id,
            'externalId' => $id,
            'source' => 'yandex',
            'name' => $name,
            'city' => 'Краснодар',
            'categories' => ['Стоматологическая клиника'],
            'address' => 'ул. Красная, '.$id.', Краснодар',
            'phones' => [$phone],
            'rating' => 4.5,
            'reviewCount' => 5,
            'coordinates' => ['lat' => 45.1, 'lon' => 39.1],
            'sourceUrl' => "https://yandex.ru/maps/org/x/{$id}/",
            'updatedAt' => now()->toIso8601String(),
        ];
    }
}
