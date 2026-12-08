<?php

namespace App\Observers;

use App\Models\DeletionRequest;
use App\Observers\Concerns\RefreshesClinicOutreachStatus;

class DeletionRequestOutreachObserver
{
    use RefreshesClinicOutreachStatus;

    public function saved(DeletionRequest $request): void
    {
        $this->refreshClinicOutreach($request->clinic_id);
    }
}
