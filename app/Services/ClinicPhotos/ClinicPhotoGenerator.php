<?php

namespace App\Services\ClinicPhotos;

use App\Models\Clinic;
use App\Models\ClinicPhoto;
use App\Support\MediaStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ClinicPhotoGenerator
{
    public function __construct(
        private readonly HarnessImageClient $client,
        private readonly ClinicPhotoEncoder $encoder,
    ) {}

    public function generateStyle(Clinic $clinic, string $style): int
    {
        $styles = config('clinic-photos.styles', []);
        $shots = config('clinic-photos.shots', []);
        if (! isset($styles[$style]) || $shots === []) {
            throw new RuntimeException("Неизвестный стиль фото: {$style}.");
        }

        $stylePrompt = (string) $styles[$style]['prompt'];
        $common = (string) config('clinic-photos.common', '');
        $aspect = (string) config('clinic-photos.aspect', '4:3');
        $resolution = (string) config('clinic-photos.resolution', '1K');
        $negative = (string) config('clinic-photos.negative', '');

        $createdPaths = [];
        $createdIds = [];
        $sort = 10;
        $disk = MediaStorage::clinicPhotosDisk();
        $persistedDisk = $disk === 'media' ? 'media' : null;

        try {
            foreach ($shots as $shotKey => $shot) {
                $prompt = "{$shot['prompt']}, {$stylePrompt}{$common}";
                $seed = crc32("{$clinic->id}|{$style}|{$shotKey}") % 2147483647;

                $binary = $this->client->generate($prompt, [
                    'aspect' => $aspect,
                    'resolution' => $resolution,
                    'negative' => $negative,
                    'seed' => $seed,
                ]);

                $encoded = $this->encoder->encode($binary);
                $base = "clinic-photos/{$clinic->id}/ai-{$style}-{$shotKey}-".Str::lower(Str::random(8));
                $path = $base.'.webp';
                $thumbPath = $base.'-thumb.webp';
                Storage::disk($disk)->put($path, $encoded['full'], ['ContentType' => 'image/webp']);
                $createdPaths[] = ['disk' => $disk, 'path' => $path];
                Storage::disk($disk)->put($thumbPath, $encoded['thumb'], ['ContentType' => 'image/webp']);
                $createdPaths[] = ['disk' => $disk, 'path' => $thumbPath];

                $photo = ClinicPhoto::query()->create([
                    'clinic_id' => $clinic->id,
                    'kind' => $shot['kind'],
                    'path' => $path,
                    'thumb_path' => $thumbPath,
                    'disk' => $persistedDisk,
                    'source' => 'generated',
                    'style' => $style,
                    'status' => 'approved',
                    'caption' => null,
                    'sort' => $sort,
                    'art_seed' => ($seed % 32767) + 1,
                ]);
                $createdIds[] = $photo->id;
                $sort += 10;
            }
        } catch (Throwable $e) {
            foreach ($createdPaths as $file) {
                Storage::disk($file['disk'])->delete($file['path']);
            }
            if ($createdIds !== []) {
                ClinicPhoto::query()->whereIn('id', $createdIds)->delete();
            }

            throw $e;
        }

        $count = DB::transaction(function () use ($clinic, $style, $createdIds): int {
            $old = ClinicPhoto::query()
                ->where('clinic_id', $clinic->id)
                ->where('source', 'generated')
                ->where('style', $style)
                ->whereNotIn('id', $createdIds)
                ->get();

            foreach ($old as $photo) {
                $photo->deleteStoredFile();
                $photo->delete();
            }

            return count($createdIds);
        });

        if ($clinic->photo_style === null) {
            $clinic->forceFill(['photo_style' => (string) config('clinic-photos.default_style', 'light')])->save();
        }

        return $count;
    }
}
