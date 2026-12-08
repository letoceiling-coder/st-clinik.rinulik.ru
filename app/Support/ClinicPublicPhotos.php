<?php

namespace App\Support;

use App\Models\Clinic;
use App\Models\ClinicPhoto;
use Illuminate\Support\Collection;

/** Какие фото клиники показывать посетителям на сайте. */
final class ClinicPublicPhotos
{
    /**
     * @param  Collection<int, ClinicPhoto>  $photos
     * @return Collection<int, ClinicPhoto>
     */
    public static function visible(Collection $photos, Clinic $clinic): Collection
    {
        $photos = $photos->reject(fn (ClinicPhoto $p) => ($p->source ?? 'upload') === 'yandex')->values();

        $uploads = $photos->filter(fn (ClinicPhoto $p) => ($p->source ?? 'upload') === 'upload' && filled($p->path));
        if ($uploads->isNotEmpty()) {
            return $uploads->values();
        }

        $style = $clinic->photo_style ?? (string) config('clinic-photos.default_style', 'light');

        return $photos
            ->filter(fn (ClinicPhoto $p) => $p->source === 'generated' && $p->style === $style)
            ->values();
    }

    /**
     * @return array{kind: string, caption: string|null, art_seed: int, url: string|null, thumb_url: string|null, is_illustration: bool}
     */
    public static function toArray(ClinicPhoto $photo): array
    {
        return [
            'kind' => $photo->kind,
            'caption' => $photo->caption,
            'art_seed' => (int) $photo->art_seed,
            'url' => $photo->url(),
            'thumb_url' => $photo->thumbUrl(),
            'is_illustration' => $photo->source === 'generated',
        ];
    }
}
