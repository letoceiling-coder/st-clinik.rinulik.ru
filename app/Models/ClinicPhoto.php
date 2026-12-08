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
        if (! $this->path) {
            return null;
        }

        $disk = $this->disk;
        if ($disk === null || $disk === '' || $disk === 'public') {
            return '/storage/'.$this->path;
        }

        if ($disk === 'media') {
            return '/media/'.$this->path;
        }

        return Storage::disk($disk)->url($this->path);
    }

    public function deleteStoredFile(): void
    {
        if (! $this->path) {
            return;
        }

        Storage::disk($this->storageDisk())->delete($this->path);
    }
}
