<?php

namespace App\Services\ClinicPhotos;

use App\Models\Clinic;
use App\Models\ClinicPhoto;

class ClinicPhotoPool
{
    /** @var list<int>|null */
    private ?array $donorIds = null;

    public function assign(Clinic $clinic): int
    {
        $hasGenerated = ClinicPhoto::query()
            ->where('clinic_id', $clinic->id)
            ->where('source', 'generated')
            ->exists();

        $hasApprovedUpload = ClinicPhoto::query()
            ->where('clinic_id', $clinic->id)
            ->where('source', 'upload')
            ->where('status', 'approved')
            ->exists();

        if ($hasGenerated || $hasApprovedUpload) {
            return 0;
        }

        $donors = $this->donorIds();
        if ($donors === []) {
            return 0;
        }

        $donorId = $donors[crc32((string) $clinic->id) % count($donors)];

        $donorPhotos = ClinicPhoto::query()
            ->where('clinic_id', $donorId)
            ->where('source', 'generated')
            ->orderBy('sort')
            ->orderBy('id')
            ->get();

        if ($donorPhotos->isEmpty()) {
            return 0;
        }

        $copied = 0;
        foreach ($donorPhotos as $photo) {
            ClinicPhoto::query()->create([
                'clinic_id' => $clinic->id,
                'kind' => $photo->kind,
                'path' => $photo->path,
                'thumb_path' => $photo->thumb_path,
                'disk' => $photo->disk,
                'source' => 'generated',
                'style' => $photo->style,
                'status' => 'approved',
                'caption' => null,
                'sort' => $photo->sort,
                'art_seed' => $photo->art_seed,
            ]);
            $copied++;
        }

        if ($clinic->photo_style === null) {
            $clinic->forceFill([
                'photo_style' => (string) config('clinic-photos.default_style', 'light'),
            ])->save();
        }

        return $copied;
    }

    /** @return list<int> */
    private function donorIds(): array
    {
        if ($this->donorIds !== null) {
            return $this->donorIds;
        }

        $styles = array_keys(config('clinic-photos.styles', []));
        if ($styles === []) {
            return $this->donorIds = [];
        }

        $required = count($styles);
        $this->donorIds = ClinicPhoto::query()
            ->where('source', 'generated')
            ->whereIn('style', $styles)
            ->select('clinic_id')
            ->groupBy('clinic_id')
            ->havingRaw('COUNT(DISTINCT style) = ?', [$required])
            ->orderBy('clinic_id')
            ->pluck('clinic_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        return $this->donorIds;
    }
}
