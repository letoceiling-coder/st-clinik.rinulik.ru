<?php

namespace App\Observers;

use App\Models\Clinic;
use App\Models\Organization;
use App\Services\Offers\ClinicOutreachStatusResolver;

class OrganizationOutreachObserver
{
    public function saved(Organization $organization): void
    {
        if (! $organization->wasChanged('owner_id')) {
            return;
        }
        Clinic::query()->where('organization_id', $organization->id)->each(function (Clinic $clinic): void {
            app(ClinicOutreachStatusResolver::class)->refresh($clinic);
        });
    }
}
