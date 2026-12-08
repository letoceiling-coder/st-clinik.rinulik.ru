<?php

namespace Tests\Feature;

use App\Models\Specialty;
use App\Services\ClinicPhotos\HarnessImageClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class GenerateSpecialtyCoversTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.harness.base_url' => 'https://harness.test',
            'services.harness.api_key' => 'hk_test',
            'services.harness.image_model' => 'media-z-image-turbo',
        ]);
    }

    public function test_command_generates_webp_cover_and_deletes_old_file(): void
    {
        Storage::fake('public');
        $this->fakeHarnessCompleted($this->tinyPng());

        $oldPath = 'specialty-covers/terapiya-demo.jpg';
        Storage::disk('public')->put($oldPath, 'old');

        $specialty = Specialty::query()->create([
            'name' => 'Терапия',
            'slug' => 'terapiya',
            'icon' => 'tooth',
            'short' => 'Тест',
            'sort' => 1,
            'is_active' => true,
            'cover_path' => $oldPath,
        ]);

        $this->artisan('specialties:generate-covers')->assertSuccessful();

        $specialty->refresh();
        $this->assertStringStartsWith('specialty-covers/ai-terapiya-', $specialty->cover_path);
        $this->assertStringEndsWith('.webp', $specialty->cover_path);
        Storage::disk('public')->assertExists($specialty->cover_path);
        Storage::disk('public')->assertMissing($oldPath);
        $this->assertSame('image/webp', getimagesizefromstring(Storage::disk('public')->get($specialty->cover_path))['mime']);
    }

    public function test_slug_option_limits_specialties(): void
    {
        Storage::fake('public');
        $this->fakeHarnessCompleted($this->tinyPng());

        $target = Specialty::query()->create([
            'name' => 'Терапия',
            'slug' => 'terapiya',
            'icon' => 'tooth',
            'short' => 'A',
            'sort' => 1,
            'is_active' => true,
        ]);
        $other = Specialty::query()->create([
            'name' => 'Хирургия',
            'slug' => 'hirurgiya',
            'icon' => 'scalpel',
            'short' => 'B',
            'sort' => 2,
            'is_active' => true,
            'cover_path' => 'specialty-covers/hirurgiya-old.jpg',
        ]);
        Storage::disk('public')->put('specialty-covers/hirurgiya-old.jpg', 'keep');

        $this->artisan('specialties:generate-covers', ['--slug' => ['terapiya']])->assertSuccessful();

        $target->refresh();
        $other->refresh();
        $this->assertStringContainsString('ai-terapiya-', (string) $target->cover_path);
        $this->assertSame('specialty-covers/hirurgiya-old.jpg', $other->cover_path);
        Storage::disk('public')->assertExists('specialty-covers/hirurgiya-old.jpg');
    }

    public function test_skips_existing_ai_cover_without_force(): void
    {
        Storage::fake('public');
        $existing = 'specialty-covers/ai-terapiya-abcdef12.webp';
        Storage::disk('public')->put($existing, 'webp');

        $specialty = Specialty::query()->create([
            'name' => 'Терапия',
            'slug' => 'terapiya',
            'icon' => 'tooth',
            'short' => 'A',
            'sort' => 1,
            'is_active' => true,
            'cover_path' => $existing,
        ]);

        Http::fake();
        $this->artisan('specialties:generate-covers')->assertSuccessful();

        $specialty->refresh();
        $this->assertSame($existing, $specialty->cover_path);
        Http::assertNothingSent();
    }

    public function test_harness_client_resolves_from_container(): void
    {
        config(['services.harness.api_key' => 'hk_test']);

        $this->assertTrue(app(HarnessImageClient::class)->configured());
    }

    private function fakeHarnessCompleted(string $png): void
    {
        Http::fake(function ($request) use ($png) {
            if ($request->method() === 'POST' && str_contains($request->url(), '/v1/media/generations')) {
                return Http::response([
                    'id' => 'gen-done',
                    'status' => 'completed',
                    'output' => [['url' => 'https://harness.test/out.png']],
                ], 200);
            }
            if ($request->url() === 'https://harness.test/out.png') {
                return Http::response($png, 200, ['Content-Type' => 'image/png']);
            }

            return Http::response(null, 404);
        });
    }

    private function tinyPng(): string
    {
        if (function_exists('imagecreatetruecolor')) {
            $img = imagecreatetruecolor(2, 2);
            ob_start();
            imagepng($img);
            imagedestroy($img);
            $png = ob_get_clean();

            return $png === false ? '' : $png;
        }

        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAAD0lEQVR42mP8/x8AAwMCAO+X2Z4AAAAASUVORK5CYII=', true);
    }
}
