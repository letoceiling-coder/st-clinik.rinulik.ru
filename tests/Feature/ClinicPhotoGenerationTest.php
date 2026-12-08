<?php

namespace Tests\Feature;

use App\Console\Commands\GenerateClinicPhotos;
use App\Http\Resources\ClinicResource;
use App\Jobs\GenerateClinicPhotosJob;
use App\Models\Clinic;
use App\Models\ClinicPhoto;
use App\Models\Organization;
use App\Models\User;
use App\Repositories\Contracts\CatalogRepository;
use App\Services\ClinicPhotos\ClinicPhotoGenerator;
use App\Services\ClinicPhotos\HarnessImageClient;
use App\Support\MediaStorage;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ClinicPhotoGenerationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
        config([
            'services.harness.base_url' => 'https://harness.test',
            'services.harness.api_key' => 'hk_test',
            'services.harness.image_model' => 'media-z-image-turbo',
        ]);
    }

    public function test_generator_creates_four_photos_and_replaces_same_style_only(): void
    {
        Storage::fake('public');
        $this->fakeHarnessCompleted($this->tinyPng());

        $clinic = $this->clinic();
        $warmPath = "clinic-photos/{$clinic->id}/ai-warm-reception-old.jpg";
        Storage::disk('public')->put($warmPath, 'warm');
        ClinicPhoto::query()->create([
            'clinic_id' => $clinic->id,
            'path' => $warmPath,
            'source' => 'generated',
            'style' => 'warm',
            'kind' => 'interior',
            'status' => 'approved',
        ]);
        $upload = ClinicPhoto::query()->create([
            'clinic_id' => $clinic->id,
            'path' => "clinic-photos/{$clinic->id}/upload.jpg",
            'source' => 'upload',
            'kind' => 'exterior',
            'status' => 'approved',
        ]);
        $oldLight = ClinicPhoto::query()->create([
            'clinic_id' => $clinic->id,
            'path' => "clinic-photos/{$clinic->id}/ai-light-old.jpg",
            'source' => 'generated',
            'style' => 'light',
            'kind' => 'interior',
            'status' => 'approved',
        ]);

        $client = HarnessImageClient::fromConfig()->withPollDelaySeconds(0);
        $count = app(ClinicPhotoGenerator::class, ['client' => $client])->generateStyle($clinic, 'light');

        $this->assertSame(4, $count);
        $this->assertSame(4, ClinicPhoto::query()->where('clinic_id', $clinic->id)->where('source', 'generated')->where('style', 'light')->count());
        $this->assertNull(ClinicPhoto::query()->find($oldLight->id));
        $this->assertSame(1, ClinicPhoto::query()->whereKey($upload->id)->count());
        $this->assertSame(1, ClinicPhoto::query()->where('clinic_id', $clinic->id)->where('style', 'warm')->count());
        $fresh = ClinicPhoto::query()->where('clinic_id', $clinic->id)->where('source', 'generated')->where('style', 'light')->first();
        $this->assertStringEndsWith('.webp', $fresh->path);
        $this->assertStringEndsWith('-thumb.webp', $fresh->thumb_path);
        Storage::disk('public')->assertExists([$fresh->path, $fresh->thumb_path]);
        $this->assertSame('image/webp', getimagesizefromstring(Storage::disk('public')->get($fresh->path))['mime']);
        $clinic->refresh();
        $this->assertSame('light', $clinic->photo_style);
    }

    public function test_failure_mid_generation_keeps_previous_photos(): void
    {
        Storage::fake('public');
        $png = $this->tinyPng();
        $calls = 0;
        Http::fake(function ($request) use ($png, &$calls) {
            if ($request->method() === 'POST' && str_contains($request->url(), '/v1/media/generations')) {
                $calls++;
                if ($calls >= 3) {
                    return Http::response(['id' => 'x', 'status' => 'failed', 'error' => 'boom'], 200);
                }

                return Http::response([
                    'id' => 'gen-'.$calls,
                    'status' => 'completed',
                    'output' => [['url' => 'https://harness.test/out.png']],
                ], 200);
            }
            if ($request->url() === 'https://harness.test/out.png') {
                return Http::response($png, 200, ['Content-Type' => 'image/png']);
            }

            return Http::response(null, 404);
        });

        $clinic = $this->clinic();
        $kept = ClinicPhoto::query()->create([
            'clinic_id' => $clinic->id,
            'path' => "clinic-photos/{$clinic->id}/ai-light-keep.jpg",
            'source' => 'generated',
            'style' => 'light',
            'kind' => 'interior',
            'status' => 'approved',
        ]);

        $client = HarnessImageClient::fromConfig()->withPollDelaySeconds(0);
        try {
            app(ClinicPhotoGenerator::class, ['client' => $client])->generateStyle($clinic, 'light');
            $this->fail('Expected exception');
        } catch (\Throwable) {
            // expected
        }

        $this->assertSame(1, ClinicPhoto::query()->whereKey($kept->id)->count());
        $this->assertSame(1, ClinicPhoto::query()->where('clinic_id', $clinic->id)->where('source', 'generated')->where('style', 'light')->count());
    }

    public function test_public_clinic_resource_visibility_rules(): void
    {
        $clinic = $this->clinic();
        ClinicPhoto::query()->create([
            'clinic_id' => $clinic->id,
            'path' => 'clinic-photos/1/yandex-1.jpg',
            'source' => 'yandex',
            'kind' => 'interior',
            'status' => 'approved',
        ]);
        ClinicPhoto::query()->create([
            'clinic_id' => $clinic->id,
            'path' => 'clinic-photos/1/gen-light.jpg',
            'source' => 'generated',
            'style' => 'light',
            'kind' => 'interior',
            'status' => 'approved',
        ]);

        $clinic->load('photos');
        $payload = (new ClinicResource($clinic))->resolve();
        $this->assertCount(1, $payload['photos']);
        $this->assertTrue($payload['photos'][0]['is_illustration']);

        ClinicPhoto::query()->create([
            'clinic_id' => $clinic->id,
            'path' => 'clinic-photos/1/real.jpg',
            'source' => 'upload',
            'kind' => 'exterior',
            'status' => 'approved',
        ]);
        $payloadUpload = (new ClinicResource($clinic->fresh()->load('photos')))->resolve();
        $this->assertCount(1, $payloadUpload['photos']);
        $this->assertFalse($payloadUpload['photos'][0]['is_illustration']);
        $this->assertStringContainsString('real.jpg', (string) $payloadUpload['photos'][0]['url']);
    }

    public function test_command_requires_clinic_or_all_and_dispatches_jobs(): void
    {
        Queue::fake();
        $clinic = $this->clinic();

        $code = Artisan::call('clinics:generate-photos');
        $this->assertSame(GenerateClinicPhotos::FAILURE, $code);
        Queue::assertNothingPushed();

        Artisan::call('clinics:generate-photos', ['--clinic' => [$clinic->id], '--style' => ['light']]);
        Queue::assertPushed(GenerateClinicPhotosJob::class, fn (GenerateClinicPhotosJob $job) => $job->clinicId === $clinic->id && $job->style === 'light');
    }

    public function test_generator_writes_to_media_disk_when_configured(): void
    {
        Storage::fake('media');
        config([
            'filesystems.disks.media.bucket' => 'clinic-photos-bucket',
            'filesystems.disks.media.key' => 'media-key',
            'filesystems.disks.media.secret' => 'media-secret',
            'clinic-photos.disk' => 'media',
        ]);
        $this->assertSame('media', MediaStorage::clinicPhotosDisk());

        $this->fakeHarnessCompleted($this->tinyPng());
        $clinic = $this->clinic();
        $client = HarnessImageClient::fromConfig()->withPollDelaySeconds(0);
        app(ClinicPhotoGenerator::class, ['client' => $client])->generateStyle($clinic, 'light');

        $photo = ClinicPhoto::query()->where('clinic_id', $clinic->id)->where('source', 'generated')->first();
        $this->assertNotNull($photo);
        $this->assertSame('media', $photo->disk);
        Storage::disk('media')->assertExists($photo->path);
        $this->assertSame('/media/'.$photo->path, $photo->url());

        $clinic->load('photos');
        $payload = (new ClinicResource($clinic))->resolve();
        $this->assertSame($photo->url(), $payload['photos'][0]['url']);
        $this->assertSame('/media/'.$photo->thumb_path, $payload['photos'][0]['thumb_url']);

        $response = $this->get($photo->url());
        $response->assertOk();
        $response->assertHeader('Content-Type', 'image/webp');
        $this->assertStringContainsString('immutable', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(Storage::disk('media')->get($photo->path), $response->streamedContent());
    }

    public function test_media_route_rejects_missing_and_foreign_files(): void
    {
        Storage::fake('media');
        Storage::disk('media')->put('clinic-photos/5/secret.txt', 'nope');
        Storage::disk('media')->put('backups/db.jpg', 'nope');

        $this->get('/media/clinic-photos/5/missing.jpg')->assertNotFound();
        $this->get('/media/clinic-photos/5/secret.txt')->assertNotFound();
        $this->get('/media/backups/db.jpg')->assertNotFound();
        $this->get('/media/clinic-photos/5/..%2F..%2Fbackups%2Fdb.jpg')->assertNotFound();
    }

    public function test_generator_falls_back_to_public_when_media_not_configured(): void
    {
        Storage::fake('public');
        config([
            'filesystems.disks.media.bucket' => null,
            'filesystems.disks.media.key' => null,
        ]);
        $this->assertSame('public', MediaStorage::clinicPhotosDisk());

        $this->fakeHarnessCompleted($this->tinyPng());
        $clinic = $this->clinic();
        $client = HarnessImageClient::fromConfig()->withPollDelaySeconds(0);
        app(ClinicPhotoGenerator::class, ['client' => $client])->generateStyle($clinic, 'light');

        $photo = ClinicPhoto::query()->where('clinic_id', $clinic->id)->where('source', 'generated')->first();
        $this->assertNotNull($photo);
        $this->assertNull($photo->disk);
        Storage::disk('public')->assertExists($photo->path);
        $this->assertSame('/storage/'.$photo->path, $photo->url());
    }

    public function test_admin_photo_style_and_generate_endpoints(): void
    {
        Queue::fake();
        config(['services.harness.api_key' => 'hk_test']);
        $clinic = $this->clinic();
        $admin = $this->superadmin();

        $this->actingAs($admin)->post(route('admin.clinics.photo-style', $clinic), ['photo_style' => 'warm'])
            ->assertRedirect();
        $this->assertSame('warm', $clinic->fresh()->photo_style);

        $this->actingAs($admin)->post(route('admin.clinics.generate-photos', $clinic), ['style' => 'studio'])
            ->assertSessionHas('success');
        Queue::assertPushed(GenerateClinicPhotosJob::class, fn (GenerateClinicPhotosJob $job) => $job->style === 'studio');
    }

    public function test_convert_command_turns_jpeg_photos_into_webp_with_thumbnails(): void
    {
        Storage::fake('public');
        $clinic = $this->clinic();
        $jpegPath = "clinic-photos/{$clinic->id}/ai-light-room-old.jpg";
        Storage::disk('public')->put($jpegPath, $this->tinyJpeg(1600, 1200));
        $photo = ClinicPhoto::query()->create([
            'clinic_id' => $clinic->id,
            'path' => $jpegPath,
            'source' => 'generated',
            'style' => 'light',
            'kind' => 'office',
            'status' => 'approved',
        ]);
        $upload = ClinicPhoto::query()->create([
            'clinic_id' => $clinic->id,
            'path' => "clinic-photos/{$clinic->id}/upload.jpg",
            'source' => 'upload',
            'kind' => 'exterior',
            'status' => 'approved',
        ]);

        $this->artisan('clinics:convert-photos')->assertSuccessful();

        $photo->refresh();
        $this->assertStringEndsWith('.webp', $photo->path);
        $this->assertStringEndsWith('-thumb.webp', $photo->thumb_path);
        Storage::disk('public')->assertMissing($jpegPath);
        $full = getimagesizefromstring(Storage::disk('public')->get($photo->path));
        $thumb = getimagesizefromstring(Storage::disk('public')->get($photo->thumb_path));
        $this->assertSame([1200, 'image/webp'], [$full[0], $full['mime']]);
        $this->assertSame([640, 'image/webp'], [$thumb[0], $thumb['mime']]);
        $this->assertSame("clinic-photos/{$clinic->id}/upload.jpg", $upload->fresh()->path);
        $this->assertSame($upload->url(), $upload->fresh()->thumbUrl());

        $this->artisan('clinics:convert-photos')->expectsOutputToContain('Пережато: 0')->assertSuccessful();
    }

    private function tinyJpeg(int $width, int $height): string
    {
        $img = imagecreatetruecolor($width, $height);
        ob_start();
        imagejpeg($img);
        imagedestroy($img);

        return (string) ob_get_clean();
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

    private function clinic(): Clinic
    {
        $organization = Organization::create(['name' => 'Org '.uniqid(), 'status' => 'active']);

        return Clinic::create([
            'organization_id' => $organization->id,
            'city_id' => app(CatalogRepository::class)->defaultCity()->id,
            'name' => 'Фото-клиника',
            'slug' => 'photo-clinic-'.uniqid(),
            'address' => 'ул. Фото, 1',
            'status' => 'published',
        ]);
    }

    private function superadmin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['role' => 'superadmin', 'status' => 'active'])->save();

        return $admin;
    }

    public function test_generation_services_resolve_from_the_container(): void
    {
        config(['services.harness.api_key' => 'test-key']);

        $this->assertTrue(app(HarnessImageClient::class)->configured());
        $this->assertInstanceOf(ClinicPhotoGenerator::class, app(ClinicPhotoGenerator::class));
    }
}
