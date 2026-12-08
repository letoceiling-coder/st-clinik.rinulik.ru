<?php

namespace App\Console\Commands;

use App\Models\Clinic;
use App\Models\ParsedOrganization;
use App\Repositories\Contracts\CatalogRepository;
use App\Services\Audit;
use App\Services\ClinicPhotos\ClinicPhotoPool;
use App\Services\Parser\ParsedOrganizationImporter;
use App\Services\ProfileMetrics;
use Illuminate\Console\Command;
use Throwable;

class PublishParsedClinics extends Command
{
    protected $signature = 'clinics:publish-parsed
        {--limit=0 : Максимум карточек для импорта (0 — без лимита)}
        {--dry-run : Только статистика, без изменений}
        {--skip-import : Не импортировать новые карточки}';

    protected $description = 'Импортировать карточки парсера, опубликовать клиники с yandex_org_id и назначить фото из пула';

    public function handle(
        ParsedOrganizationImporter $importer,
        ClinicPhotoPool $pool,
        ProfileMetrics $metrics,
        CatalogRepository $catalog,
    ): int {
        $dryRun = (bool) $this->option('dry-run');
        $limit = max(0, (int) $this->option('limit'));
        $skipImport = (bool) $this->option('skip-import');

        $stats = [
            'imported' => 0,
            'import_skipped' => 0,
            'published' => 0,
            'photos_assigned' => 0,
            'photos_rows' => 0,
        ];
        /** @var array<string, int> $skipReasons */
        $skipReasons = [];
        $attempts = 0;

        if (! $skipImport) {
            $importBase = ParsedOrganization::query()
                ->whereIn('status', ['new', 'reviewed'])
                ->whereNull('clinic_id')
                ->whereNotNull('city_id')
                ->orderBy('id');
            $importTotal = $limit > 0 ? min($limit, (clone $importBase)->count()) : (clone $importBase)->count();

            $bar = $this->output->createProgressBar($importTotal);
            $bar->setFormat(' Импорт %current%/%max% [%bar%] %percent:3s%%');
            $bar->start();

            $importBase->chunkById(200, function ($parsedRows) use ($importer, $dryRun, &$stats, &$skipReasons, &$attempts, $limit, $bar): bool {
                foreach ($parsedRows as $parsed) {
                    if ($limit > 0 && $attempts >= $limit) {
                        return false;
                    }
                    $attempts++;
                    $bar->advance();
                    if ($dryRun) {
                        $stats['imported']++;

                        continue;
                    }
                    try {
                        $importer->import($parsed, null, false);
                        $stats['imported']++;
                    } catch (Throwable $e) {
                        $stats['import_skipped']++;
                        $msg = $e->getMessage();
                        $skipReasons[$msg] = ($skipReasons[$msg] ?? 0) + 1;
                    }
                }

                return true;
            });

            $bar->finish();
            $this->newLine(2);
        }

        $publishQuery = Clinic::query()
            ->whereNotNull('yandex_org_id')
            ->whereIn('status', ['draft', 'pending', 'approved']);

        $toPublishCount = (clone $publishQuery)->count();
        if ($dryRun) {
            $stats['published'] = $toPublishCount;
        } else {
            $stats['published'] = $publishQuery->update(['status' => 'published']);
        }

        $photoClinics = Clinic::query()
            ->whereNotNull('yandex_org_id')
            ->where('status', 'published')
            ->orderBy('id')
            ->get();

        $photoBar = $this->output->createProgressBar($photoClinics->count());
        $photoBar->setFormat(' Фото %current%/%max% [%bar%] %percent:3s%%');
        $photoBar->start();

        foreach ($photoClinics as $clinic) {
            $photoBar->advance();
            if ($dryRun) {
                continue;
            }
            try {
                $rows = $pool->assign($clinic);
                if ($rows > 0) {
                    $stats['photos_assigned']++;
                    $stats['photos_rows'] += $rows;
                }
                $metrics->recalcClinic($clinic);
            } catch (Throwable $e) {
                $this->warn("Клиника {$clinic->id}: {$e->getMessage()}");
            }
        }

        $photoBar->finish();
        $this->newLine(2);

        if (! $dryRun) {
            $catalog->flush();
            Audit::log('parser.bulk_published', null, $stats);
        }

        $this->table(['Показатель', 'Значение'], [
            ['Импортировано карточек', (string) $stats['imported']],
            ['Пропущено при импорте', (string) $stats['import_skipped']],
            ['Опубликовано клиник', (string) $stats['published']],
            ['Клиник с новыми фото', (string) $stats['photos_assigned']],
            ['Строк фото из пула', (string) $stats['photos_rows']],
            ['Режим', $dryRun ? 'dry-run' : 'запись'],
        ]);

        if ($skipReasons !== []) {
            $this->newLine();
            $this->info('Причины пропуска импорта:');
            foreach ($skipReasons as $message => $count) {
                $this->line("  [{$count}] {$message}");
            }
        }

        return self::SUCCESS;
    }
}
