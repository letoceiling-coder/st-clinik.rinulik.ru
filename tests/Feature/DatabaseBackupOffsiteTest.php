<?php

namespace Tests\Feature;

use App\Services\DatabaseBackupOffsite;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DatabaseBackupOffsiteTest extends TestCase
{
    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_sqlite_backup_is_refused(): void
    {
        // CI гоняет тесты на PostgreSQL, поэтому SQLite задаём явно.
        config()->set('database.default', 'sqlite');

        $this->artisan('db:backup')->assertFailed();
    }

    public function test_daily_backup_is_scheduled_at_three_thirty(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'db:backup'));

        $this->assertNotNull($event);
        $this->assertSame('30 3 * * *', $event->expression);
    }

    public function test_bucket_keeps_last_seven_days_and_deletes_older_dumps_only(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-21 03:30:00', 'Europe/Moscow'));
        Storage::fake('backups');

        $disk = Storage::disk('backups');
        $disk->put('db/db-20261121-033000.sql.gz', 'today');
        $disk->put('db/db-20261114-033000.sql.gz', 'exactly-seven-days');
        $disk->put('db/db-20261114-032959.sql.gz', 'one-second-older');
        $disk->put('db/db-20261113-033000.sql.gz', 'eight-days');
        $disk->put('db/readme.txt', 'not a dump');
        $disk->put('db-20200101-000000.sql.gz', 'outside the dump directory');

        $deleted = app(DatabaseBackupOffsite::class)->pruneOlderThanDays();

        $this->assertSame(2, $deleted);
        $disk->assertExists('db/db-20261121-033000.sql.gz');
        $disk->assertExists('db/db-20261114-033000.sql.gz');
        $disk->assertMissing('db/db-20261114-032959.sql.gz');
        $disk->assertMissing('db/db-20261113-033000.sql.gz');
        $disk->assertExists('db/readme.txt');
        $disk->assertExists('db-20200101-000000.sql.gz');
    }

    public function test_upload_writes_the_dump_under_the_db_prefix(): void
    {
        Storage::fake('backups');
        $path = storage_path('framework/testing-db-backup.sql.gz');
        file_put_contents($path, str_repeat('x', 128));

        try {
            $remotePath = app(DatabaseBackupOffsite::class)->upload($path);

            $this->assertSame('db/testing-db-backup.sql.gz', $remotePath);
            Storage::disk('backups')->assertExists($remotePath);
        } finally {
            @unlink($path);
        }
    }
}
