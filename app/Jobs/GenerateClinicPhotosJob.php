<?php

namespace App\Jobs;

use App\Models\Clinic;
use App\Services\Audit;
use App\Services\ClinicPhotos\ClinicPhotoGenerator;
use App\Services\ClinicPhotos\HarnessImageClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class GenerateClinicPhotosJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    /** Отдельная очередь: воркер берёт её только когда пуста default, уведомления не ждут генерацию. */
    public const QUEUE = 'media';

    public function __construct(public int $clinicId, public string $style)
    {
        $this->afterCommit();
        $this->onQueue(self::QUEUE);
    }

    public function handle(ClinicPhotoGenerator $generator, HarnessImageClient $client): void
    {
        if (! $client->configured()) {
            Log::warning('GenerateClinicPhotosJob: harness не настроен, пропуск.', [
                'clinic_id' => $this->clinicId,
                'style' => $this->style,
            ]);

            return;
        }

        $clinic = Clinic::query()->find($this->clinicId);
        if ($clinic === null) {
            Log::warning('GenerateClinicPhotosJob: клиника не найдена.', ['clinic_id' => $this->clinicId]);

            return;
        }

        $count = $generator->generateStyle($clinic, $this->style);
        Audit::log('clinic.photos_generated', $clinic, ['style' => $this->style, 'count' => $count]);
    }
}
