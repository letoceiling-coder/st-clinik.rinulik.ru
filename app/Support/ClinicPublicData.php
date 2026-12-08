<?php

namespace App\Support;

use App\Models\Clinic;
use App\Services\Audit;

/** Правило публичного профиля клиники до согласия владельца на публикацию данных. */
final class ClinicPublicData
{
    public static function restricted(Clinic $clinic): bool
    {
        return ! $clinic->hasPublicDataConsent();
    }

    public static function grant(Clinic $clinic): void
    {
        if ($clinic->hasPublicDataConsent()) {
            return;
        }

        $clinic->forceFill(['public_data_consent_at' => now()])->save();
        Audit::log('clinic.public_data_consent', $clinic);
    }
}
