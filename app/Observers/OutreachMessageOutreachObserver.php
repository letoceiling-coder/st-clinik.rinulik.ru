<?php

namespace App\Observers;

use App\Models\OutreachMessage;
use App\Observers\Concerns\RefreshesClinicOutreachStatus;

class OutreachMessageOutreachObserver
{
    use RefreshesClinicOutreachStatus;

    public function created(OutreachMessage $message): void
    {
        if ($message->direction !== 'in') {
            return;
        }
        $this->refreshClinicOutreach($message->clinic_id);
    }
}
