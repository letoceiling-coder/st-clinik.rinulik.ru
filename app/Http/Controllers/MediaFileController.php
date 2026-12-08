<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Отдаёт фото из закрытого бакета Selectel (диск media). Имена файлов уникальны,
 * поэтому браузер кэширует их на год. Маршрут без web-middleware: без сессии и cookies.
 */
class MediaFileController extends Controller
{
    private const TYPES = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
    ];

    public function __invoke(string $path): StreamedResponse
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        abort_unless(isset(self::TYPES[$extension]) && ! str_contains($path, '..'), 404);

        $disk = Storage::disk('media');

        try {
            $stream = $disk->readStream($path);
        } catch (\Throwable) {
            $stream = null;
        }
        abort_if($stream === null || $stream === false, 404);

        return response()->stream(function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => self::TYPES[$extension],
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
