<?php

namespace App\Services\ClinicPhotos;

use GdImage;
use RuntimeException;

/** Готовит фото клиники для сайта: полный кадр и превью для карточек каталога, оба в WebP. */
class ClinicPhotoEncoder
{
    /**
     * @return array{full: string, thumb: string}
     */
    public function encode(string $binary): array
    {
        $image = $this->decode($binary);

        try {
            $full = $this->resize($image, (int) config('clinic-photos.max_width', 1200));
            $fullWebp = $this->toWebp($full, (int) config('clinic-photos.webp_quality', 80));

            $thumb = $this->resize($image, (int) config('clinic-photos.thumb_width', 640));
            $thumbWebp = $this->toWebp($thumb, (int) config('clinic-photos.thumb_quality', 76));
        } finally {
            imagedestroy($image);
        }

        return ['full' => $fullWebp, 'thumb' => $thumbWebp];
    }

    public function encodeFull(string $binary, int $maxWidth, int $quality): string
    {
        $image = $this->decode($binary);

        try {
            $full = $this->resize($image, $maxWidth);

            return $this->toWebp($full, $quality);
        } finally {
            imagedestroy($image);
        }
    }

    private function decode(string $binary): GdImage
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagewebp')) {
            throw new RuntimeException('Расширение GD с поддержкой WebP не установлено.');
        }

        $image = @imagecreatefromstring($binary);
        if ($image === false) {
            throw new RuntimeException('Не удалось прочитать изображение.');
        }

        return $image;
    }

    /** Возвращает уменьшенную копию; исходник не меняется и не освобождается. */
    private function resize(GdImage $image, int $maxWidth): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);

        $newWidth = $width > $maxWidth && $maxWidth > 0 ? $maxWidth : $width;
        $newHeight = $newWidth === $width ? $height : (int) max(1, round($height * ($newWidth / $width)));

        $resized = imagecreatetruecolor($newWidth, $newHeight);
        if ($resized === false) {
            throw new RuntimeException('Не удалось изменить размер изображения.');
        }
        imagecopyresampled($resized, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        return $resized;
    }

    private function toWebp(GdImage $image, int $quality): string
    {
        ob_start();
        $ok = imagewebp($image, null, $quality);
        imagedestroy($image);
        $webp = ob_get_clean();

        if (! $ok || $webp === false || $webp === '') {
            throw new RuntimeException('Не удалось сохранить WebP.');
        }

        return $webp;
    }
}
