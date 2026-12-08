<?php

namespace App\Services\Clinics;

use App\Models\ClinicStatEvent;

class ClinicStatRecorder
{
    public function record(int $clinicId, string $event): void
    {
        if (! in_array($event, ClinicStatEvent::EVENTS, true)) {
            return;
        }

        try {
            ClinicStatEvent::create([
                'clinic_id' => $clinicId,
                'event' => $event,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function isBot(?string $userAgent): bool
    {
        if ($userAgent === null || $userAgent === '') {
            return true;
        }

        return (bool) preg_match(
            '/bot|crawl|spider|slurp|yandex(bot|images)|googlebot|bingbot|headless|lighthouse/i',
            $userAgent,
        );
    }
}
