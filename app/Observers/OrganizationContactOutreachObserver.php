<?php

namespace App\Observers;

use App\Models\OrganizationContact;
use App\Observers\Concerns\RefreshesClinicOutreachStatus;

class OrganizationContactOutreachObserver
{
    use RefreshesClinicOutreachStatus;

    public function saved(OrganizationContact $contact): void
    {
        $this->refreshClinicOutreach($contact->clinic_id);
    }

    public function deleted(OrganizationContact $contact): void
    {
        $this->refreshClinicOutreach($contact->clinic_id);
    }
}
