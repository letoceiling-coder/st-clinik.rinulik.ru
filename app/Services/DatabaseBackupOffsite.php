<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** Выгрузка дампа базы в приватный S3 и удаление копий старше срока хранения. */
class DatabaseBackupOffsite
{
    public const RETENTION_DAYS = 7;

    public const DIRECTORY = 'db';

    public function isConfigured(): bool
    {
        return filled(config('filesystems.disks.backups.bucket'))
            && filled(config('filesystems.disks.backups.secret'));
    }

    public function upload(string $localPath): string
    {
        $remotePath = self::DIRECTORY.'/'.basename($localPath);
        $stream = fopen($localPath, 'rb');

        if ($stream === false) {
            throw new \RuntimeException('Не удалось прочитать локальную копию базы.');
        }

        try {
            Storage::disk('backups')->writeStream($remotePath, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $remotePath;
    }

    /** Удаляет из бакета только дампы `db/db-YYYYMMDD-HHMMSS.sql.gz` старше срока. */
    public function pruneOlderThanDays(int $days = self::RETENTION_DAYS): int
    {
        $days = max(1, $days);
        $cutoff = CarbonImmutable::now()->subDays($days);
        $disk = Storage::disk('backups');
        $deleted = 0;

        foreach ($disk->files(self::DIRECTORY) as $path) {
            if (! $this->isExpiredDump($path, $cutoff)) {
                continue;
            }

            $disk->delete($path);
            $deleted++;
        }

        return $deleted;
    }

    private function isExpiredDump(string $path, CarbonImmutable $cutoff): bool
    {
        $name = basename($path);
        if (! preg_match('/^db-(\d{8})-(\d{6})\.sql\.gz$/', $name, $matches)) {
            return false;
        }

        try {
            $created = CarbonImmutable::createFromFormat('!Ymd-His', $matches[1].'-'.$matches[2]);
        } catch (Throwable) {
            return false;
        }

        return $created !== false && $created->lt($cutoff);
    }
}
