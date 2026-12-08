<?php

namespace App\Support;

/** Выбор диска для сгенерированных фото клиник: закрытый бакет Selectel (отдаётся через /media) или локальный public. */
final class MediaStorage
{
    public static function clinicPhotosDisk(): string
    {
        $preferred = (string) config('clinic-photos.disk', 'media');
        if ($preferred !== 'media') {
            return $preferred;
        }

        return self::mediaDiskReady() ? 'media' : 'public';
    }

    public static function mediaDiskReady(): bool
    {
        $disk = config('filesystems.disks.media', []);

        return filled($disk['bucket'] ?? null)
            && filled($disk['key'] ?? null)
            && filled($disk['secret'] ?? null);
    }
}
