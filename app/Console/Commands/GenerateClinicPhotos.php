<?php

namespace App\Console\Commands;

use App\Jobs\GenerateClinicPhotosJob;
use App\Models\Clinic;
use App\Models\ClinicPhoto;
use Illuminate\Console\Command;
use Throwable;

class GenerateClinicPhotos extends Command
{
    protected $signature = 'clinics:generate-photos
        {--clinic=* : id клиник}
        {--all : все клиники, кроме удалённых/отклонённых}
        {--style=* : light|warm|studio, по умолчанию все}
        {--missing : только клиники без сгенерированных фото этого стиля}
        {--sync : выполнить сразу, без очереди}';

    protected $description = 'Поставить в очередь генерацию фото-иллюстраций клиник через harness.';

    public function handle(): int
    {
        $clinicIds = array_map('intval', (array) $this->option('clinic'));
        $useAll = (bool) $this->option('all');

        if ($clinicIds === [] && ! $useAll) {
            $this->error('Укажите --clinic=ID или --all.');

            return self::FAILURE;
        }

        $styles = $this->resolveStyles();
        if ($styles === []) {
            $this->error('Нет подходящих стилей. Допустимы: light, warm, studio.');

            return self::FAILURE;
        }

        $query = Clinic::query()->whereNotIn('status', ['deleted', 'rejected']);
        if ($clinicIds !== []) {
            $query->whereIn('id', $clinicIds);
        }

        $clinics = $query->pluck('id');
        $dispatched = 0;
        $failed = 0;

        foreach ($clinics as $clinicId) {
            foreach ($styles as $style) {
                if ($this->option('missing') && ClinicPhoto::query()
                    ->where('clinic_id', $clinicId)
                    ->where('source', 'generated')
                    ->where('style', $style)
                    ->exists()) {
                    continue;
                }

                if ($this->option('sync')) {
                    try {
                        GenerateClinicPhotosJob::dispatchSync((int) $clinicId, $style);
                        $this->line("Клиника {$clinicId}, стиль {$style}: готово.");
                    } catch (Throwable $e) {
                        $failed++;
                        $this->warn("Клиника {$clinicId}, стиль {$style}: {$e->getMessage()}");

                        continue;
                    }
                } else {
                    GenerateClinicPhotosJob::dispatch((int) $clinicId, $style);
                }
                $dispatched++;
            }
        }

        $this->info("Задач генерации: {$dispatched} (клиник: {$clinics->count()}, стилей: ".count($styles).'), с ошибкой: '.$failed.'.');

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function resolveStyles(): array
    {
        $configured = array_keys(config('clinic-photos.styles', []));
        $requested = array_values(array_filter((array) $this->option('style')));
        if ($requested === []) {
            return $configured;
        }

        $valid = array_values(array_intersect($requested, $configured));

        return $valid;
    }
}
