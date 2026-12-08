<?php

namespace App\Observers;

use App\Models\CampaignRecipient;
use App\Observers\Concerns\RefreshesClinicOutreachStatus;

class CampaignRecipientOutreachObserver
{
    use RefreshesClinicOutreachStatus;

    public function saved(CampaignRecipient $recipient): void
    {
        $this->refreshClinicOutreach($recipient->clinic_id);
    }

    public function deleted(CampaignRecipient $recipient): void
    {
        $this->refreshClinicOutreach($recipient->clinic_id);
    }
}
