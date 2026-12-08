<?php

namespace App\Observers\Concerns;

use App\Models\Clinic;
use App\Services\Offers\ClinicOutreachStatusResolver;

trait RefreshesClinicOutreachStatus
{
    protected function refreshClinicOutreach(?int $clinicId): void
    {
        if ($clinicId === null) {
            return;
        }
        $clinic = Clinic::query()->find($clinicId);
        if ($clinic !== null) {
            app(ClinicOutreachStatusResolver::class)->refresh($clinic);
        }
    }
}
