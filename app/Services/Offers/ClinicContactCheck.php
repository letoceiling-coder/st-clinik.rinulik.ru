<?php

namespace App\Services\Offers;

use App\Models\Clinic;
use App\Models\OrganizationContact;
use Illuminate\Support\Facades\Log;

/** Проверка контактов одной клиники для outreach (без отправки сообщений). */
class ClinicContactCheck
{
    /** @var list<string> */
    private const TYPED_TYPES = ['telegram', 'max', 'vk', 'email'];

    /** @var list<string> */
    private const PRESENCE_CHANNELS = ['telegram', 'whatsapp', 'max'];

    public function __construct(
        private readonly PhonePresenceChecker $presence,
        private readonly ContactValidator $validator,
    ) {}

    /**
     * @return array{paused: bool, wait: int}
     */
    public function check(Clinic $clinic): array
    {
        if (! $this->clinicHasReachableContacts($clinic)) {
            return ['paused' => false, 'wait' => 0];
        }

        $phoneResult = $this->presence->checkClinic($clinic, self::PRESENCE_CHANNELS);
        if ($phoneResult['pause'] !== null) {
            return ['paused' => true, 'wait' => max(0, (int) $phoneResult['wait'])];
        }

        $typed = OrganizationContact::query()
            ->where('clinic_id', $clinic->id)
            ->where('do_not_contact', false)
            ->whereIn('type', self::TYPED_TYPES)
            ->orderBy('id')
            ->get();

        foreach ($typed as $contact) {
            $this->validator->check($contact, true);
        }

        return ['paused' => false, 'wait' => 0];
    }

    public function logDailyLimit(string $message): void
    {
        Log::warning('outreach.check_contacts_job: '.$message);
    }

    private function clinicHasReachableContacts(Clinic $clinic): bool
    {
        return OrganizationContact::query()
            ->where('clinic_id', $clinic->id)
            ->where('do_not_contact', false)
            ->exists();
    }
}
