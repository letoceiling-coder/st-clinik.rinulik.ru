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

                $jpeg = $this->toJpeg($binary);
                $path = "clinic-photos/{$clinic->id}/ai-{$style}-{$shotKey}-".Str::lower(Str::random(8)).'.jpg';
                Storage::disk($disk)->put($path, $jpeg, ['ContentType' => 'image/jpeg']);
                $createdPaths[] = ['disk' => $disk, 'path' => $path];

                $photo = ClinicPhoto::query()->create([
                    'clinic_id' => $clinic->id,
                    'kind' => $shot['kind'],
                    'path' => $path,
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

    private function toJpeg(string $binary): string
    {
        if (! function_exists('imagecreatefromstring')) {
            throw new RuntimeException('Расширение GD не установлено.');
        }

        $image = @imagecreatefromstring($binary);
        if ($image === false) {
            throw new RuntimeException('Не удалось прочитать сгенерированное изображение.');
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $maxWidth = (int) config('clinic-photos.max_width', 1200);
        $quality = (int) config('clinic-photos.jpeg_quality', 82);

        if ($width > $maxWidth && $width > 0) {
            $newWidth = $maxWidth;
            $newHeight = (int) max(1, round($height * ($maxWidth / $width)));
            $resized = imagecreatetruecolor($newWidth, $newHeight);
            if ($resized === false) {
                imagedestroy($image);
                throw new RuntimeException('Не удалось изменить размер изображения.');
            }
            imagecopyresampled($resized, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
            imagedestroy($image);
            $image = $resized;
        }

        ob_start();
        imagejpeg($image, null, $quality);
        imagedestroy($image);
        $jpeg = ob_get_clean();

        if ($jpeg === false || $jpeg === '') {
            throw new RuntimeException('Не удалось сохранить JPEG.');
        }

        return $jpeg;
    }
}
