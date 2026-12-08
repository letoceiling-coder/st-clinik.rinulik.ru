<?php

namespace App\Console\Commands;

use App\Models\ClinicPhoto;
use App\Services\ClinicPhotos\ClinicPhotoEncoder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class ConvertClinicPhotos extends Command
{
    protected $signature = 'clinics:convert-photos
        {--clinic=* : id клиник, по умолчанию все}';

    protected $description = 'Пережать сгенерированные фото клиник в WebP и сделать превью для каталога.';

    public function handle(ClinicPhotoEncoder $encoder): int
    {
        $clinicIds = array_map('intval', (array) $this->option('clinic'));

        $query = ClinicPhoto::query()
            ->where('source', 'generated')
            ->where(fn ($q) => $q->whereNull('thumb_path')->orWhere('path', 'not like', '%.webp'))
            ->orderBy('id');
        if ($clinicIds !== []) {
            $query->whereIn('clinic_id', $clinicIds);
        }

        $converted = 0;
        $failed = 0;

        $query->chunkById(50, function ($photos) use ($encoder, &$converted, &$failed): void {
            foreach ($photos as $photo) {
                try {
                    $this->convert($photo, $encoder);
                    $converted++;
                } catch (Throwable $e) {
                    $failed++;
                    $this->warn("Фото {$photo->id}: {$e->getMessage()}");
                }
            }
        });

        $this->info("Пережато: {$converted}, с ошибкой: {$failed}.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function convert(ClinicPhoto $photo, ClinicPhotoEncoder $encoder): void
    {
        $disk = Storage::disk($photo->storageDisk());
        $oldPath = (string) $photo->path;
        $oldThumb = $photo->thumb_path;

        $encoded = $encoder->encode((string) $disk->get($oldPath));

        $base = preg_replace('/\.[A-Za-z0-9]+$/', '', $oldPath).'-'.Str::lower(Str::random(4));
        $path = $base.'.webp';
        $thumbPath = $base.'-thumb.webp';

        $disk->put($path, $encoded['full'], ['ContentType' => 'image/webp']);
        $disk->put($thumbPath, $encoded['thumb'], ['ContentType' => 'image/webp']);

        $photo->forceFill(['path' => $path, 'thumb_path' => $thumbPath])->save();

        $disk->delete(array_values(array_filter([$oldPath, $oldThumb])));
    }
}
