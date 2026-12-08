<?php

namespace App\Observers;

use App\Models\Clinic;
use App\Services\Offers\ClinicOutreachStatusResolver;

class ClinicOutreachStatusObserver
{
    public function updated(Clinic $clinic): void
    {
        if ($clinic->wasChanged(['outreach_opt_out_at', 'organization_id', 'status', 'hidden_reason'])) {
            app(ClinicOutreachStatusResolver::class)->refresh($clinic);
        }
    }
}
