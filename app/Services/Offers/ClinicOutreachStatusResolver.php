<?php

namespace App\Services\Offers;

use App\Models\CampaignRecipient;
use App\Models\Clinic;
use App\Models\DeletionRequest;
use App\Models\OrganizationContact;
use App\Models\OutreachMessage;
use App\Rules\RussianPhone;
use App\Support\OutreachStatus;
use Illuminate\Database\Eloquent\Builder;

class ClinicOutreachStatusResolver
{
    public function __construct(
        private readonly ContactAvailability $availability,
    ) {}

    public function resolve(Clinic $clinic): string
    {
        if (DeletionRequest::query()->where('clinic_id', $clinic->id)->where('status', 'kept')->exists()) {
            return OutreachStatus::DATA_DELETED;
        }
        if ($clinic->hidden_reason === Clinic::HIDDEN_BY_OWNER_REQUEST
            && DeletionRequest::query()->where('clinic_id', $clinic->id)->whereNotNull('executed_at')->exists()) {
            return OutreachStatus::DATA_DELETED;
        }

        if ($clinic->outreach_opt_out_at !== null) {
            return OutreachStatus::REFUSED;
        }
        if (DeletionRequest::query()->where('clinic_id', $clinic->id)->where('status', 'pending')->exists()) {
            return OutreachStatus::REFUSED;
        }
        if (CampaignRecipient::query()->where('clinic_id', $clinic->id)->where(function (Builder $q): void {
            $q->where('status', 'unsubscribed')->orWhereNotNull('unsubscribed_at');
        })->exists()) {
            return OutreachStatus::REFUSED;
        }

        $clinic->loadMissing('organization');
        if (! $clinic->isOwnerless()) {
            return OutreachStatus::CONNECTED;
        }
        if (CampaignRecipient::query()->where('clinic_id', $clinic->id)->whereNotNull('connected_at')->exists()) {
            return OutreachStatus::CONNECTED;
        }

        if (CampaignRecipient::query()->where('clinic_id', $clinic->id)->where(function (Builder $q): void {
            $q->whereNotNull('clicked_at')->orWhereNotNull('demo_opened_at')->orWhereNotNull('replied_at');
        })->exists()) {
            return OutreachStatus::INTERESTED;
        }

        if (CampaignRecipient::query()->where('clinic_id', $clinic->id)->whereNotNull('chat_replied_at')->exists()) {
            return OutreachStatus::REPLIED;
        }
        if (OutreachMessage::query()
            ->where('clinic_id', $clinic->id)
            ->where('direction', 'in')
            ->where('is_test', false)
            ->exists()) {
            return OutreachStatus::REPLIED;
        }

        $hasPending = $this->hasPendingInRunningCampaigns($clinic->id);
        $last = $this->nonTestSentQuery($clinic->id)->orderByDesc('sent_at')->first();
        if ($hasPending && $last === null) {
            return OutreachStatus::QUEUED;
        }
        if ($last !== null) {
            return $this->statusFromLastSent($last, $hasPending);
        }

        if (CampaignRecipient::query()->where('clinic_id', $clinic->id)->exists()
            && ! CampaignRecipient::query()->where('clinic_id', $clinic->id)->whereNotNull('sent_at')->exists()
            && ! CampaignRecipient::query()->where('clinic_id', $clinic->id)->whereIn('status', ['queued', 'waiting'])->exists()
            && CampaignRecipient::query()->where('clinic_id', $clinic->id)->where('status', 'failed')->exists()) {
            return OutreachStatus::ERROR;
        }

        $channels = $this->availability->forClinic($clinic);
        $hasTrueChannel = collect(['telegram', 'whatsapp', 'max', 'vk', 'email'])
            ->contains(fn (string $ch): bool => ($channels[$ch] ?? null) === true);
        if ($hasTrueChannel) {
            return OutreachStatus::READY;
        }

        if (! $hasTrueChannel && ! $this->hasUncheckedContacts($clinic)) {
            return OutreachStatus::NO_CONTACTS;
        }
        if (! OrganizationContact::query()->where('clinic_id', $clinic->id)->exists()
            && ! filled($clinic->phone)
            && ! filled($clinic->email)) {
            return OutreachStatus::NO_CONTACTS;
        }

        return OutreachStatus::UNCHECKED;
    }

    /**
     * Есть ли контакт, который ещё не проверяли: мобильный номер без проверки в каком-то
     * мессенджере или ссылка (Telegram, MAX, ВКонтакте, почта) без результата проверки.
     */
    private function hasUncheckedContacts(Clinic $clinic): bool
    {
        $contacts = OrganizationContact::query()
            ->where('clinic_id', $clinic->id)
            ->where('do_not_contact', false)
            ->get(['type', 'value', 'presence', 'check_status']);

        // Мобильный из карточки, которого ещё нет среди контактов, — тоже не проверен.
        $cardPhone = RussianPhone::normalize((string) $clinic->phone);
        if (preg_match('/^\+79\d{9}$/', $cardPhone) === 1
            && ! $contacts->contains(fn (OrganizationContact $c) => $c->type === 'phone' && RussianPhone::normalize((string) $c->value) === $cardPhone)) {
            return true;
        }

        foreach ($contacts as $contact) {
            if ($contact->type === 'phone') {
                $phone = RussianPhone::normalize((string) $contact->value);
                if (preg_match('/^\+79\d{9}$/', $phone) !== 1) {
                    continue;
                }
                $presence = (array) ($contact->presence ?? []);
                foreach (['telegram', 'whatsapp', 'max'] as $channel) {
                    if (! is_array($presence[$channel] ?? null) || empty($presence[$channel]['checked_at'])) {
                        return true;
                    }
                }

                continue;
            }
            if (in_array($contact->type, ['telegram', 'max', 'vk', 'email'], true)
                && ! in_array((string) $contact->check_status, ['ok', 'invalid', 'not_found'], true)) {
                return true;
            }
        }

        return false;
    }

    public function refresh(Clinic $clinic): string
    {
        $status = $this->resolve($clinic);
        if ($clinic->outreach_status === $status) {
            return $status;
        }

        $clinic->forceFill([
            'outreach_status' => $status,
            'outreach_status_at' => now(),
        ])->saveQuietly();

        return $status;
    }

    public function refreshMany(iterable $clinicIds): void
    {
        foreach ($clinicIds as $clinicId) {
            $clinic = Clinic::query()->find($clinicId);
            if ($clinic !== null) {
                $this->refresh($clinic);
            }
        }
    }

    /** @return Builder<CampaignRecipient> */
    private function nonTestSentQuery(int $clinicId): Builder
    {
        return CampaignRecipient::query()
            ->where('clinic_id', $clinicId)
            ->whereNotNull('sent_at')
            ->where(function (Builder $q): void {
                $q->whereDoesntHave('outreachMessages', fn (Builder $m) => $m->where('direction', 'out'))
                    ->orWhereHas('outreachMessages', fn (Builder $m) => $m->where('direction', 'out')->where('is_test', false));
            });
    }

    private function hasPendingInRunningCampaigns(int $clinicId): bool
    {
        return CampaignRecipient::query()
            ->where('clinic_id', $clinicId)
            ->whereIn('status', ['queued', 'waiting'])
            ->whereHas('campaign', fn (Builder $q) => $q->where('status', 'running'))
            ->exists();
    }

    private function statusFromLastSent(CampaignRecipient $last, bool $hasPending): string
    {
        if ($last->opened_at !== null || $last->chat_read_at !== null) {
            return OutreachStatus::READ;
        }

        $message = OutreachMessage::query()
            ->where('campaign_recipient_id', $last->id)
            ->where('direction', 'out')
            ->where('is_test', false)
            ->orderByDesc('id')
            ->first(['read_at', 'delivered_at']);

        if ($message?->read_at !== null) {
            return OutreachStatus::READ;
        }
        if ($last->delivered_at !== null || $message?->delivered_at !== null) {
            return OutreachStatus::DELIVERED;
        }

        $delayHours = (int) config('outreach.chain.step_delay_hours', 72);
        if (! $hasPending && $last->sent_at !== null && $last->sent_at->lte(now()->subHours($delayHours))) {
            return OutreachStatus::NO_ANSWER;
        }

        return OutreachStatus::SENT;
    }
}
