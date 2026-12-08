<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class ClinicPhoto extends Model
{
    protected $guarded = [];

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function storageDisk(): string
    {
        $disk = $this->disk;

        return $disk === null || $disk === '' || $disk === 'public' ? 'public' : $disk;
    }

    public function url(): ?string
    {
        return $this->urlFor($this->path);
    }

    /** Превью для карточек каталога; у загруженных фото его нет, тогда отдаём полный кадр. */
    public function thumbUrl(): ?string
    {
        return $this->urlFor($this->thumb_path) ?? $this->url();
    }

    private function urlFor(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        $disk = $this->disk;
        if ($disk === null || $disk === '' || $disk === 'public') {
            return '/storage/'.$path;
        }

        if ($disk === 'media') {
            return '/media/'.$path;
        }

        return Storage::disk($disk)->url($path);
    }

    public function deleteStoredFile(): void
    {
        $paths = array_values(array_filter([$this->path, $this->thumb_path]));
        if ($paths === []) {
            return;
        }

        Storage::disk($this->storageDisk())->delete($paths);
    }
}
