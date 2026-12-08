<?php

namespace App\Services\Offers;

use App\Models\CampaignRecipient;
use App\Models\Clinic;
use App\Models\DeletionRequest;
use App\Models\Offer;
use App\Models\OrganizationContact;
use App\Models\OutreachSuppression;
use App\Models\ParsedOrganization;
use App\Models\Payment;
use App\Models\StopListEntry;
use App\Models\User;
use App\Notifications\SystemAlertNotification;
use App\Rules\RussianPhone;
use App\Services\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class OptOutService
{
    public function stop(Clinic $clinic, string $source, ?Offer $offer = null): void
    {
        $clinic->loadMissing('organization');
        $parsed = ParsedOrganization::query()->where('clinic_id', $clinic->id)->first();

        // Без записи парсера условие по parsed_organization_id не добавляем: orWhere(…, null) выбрал бы
        // контакты всех клиник, у которых нет привязки к парсеру.
        $contacts = OrganizationContact::query()
            ->where(function ($q) use ($clinic, $parsed): void {
                $q->where('clinic_id', $clinic->id);
                if ($parsed !== null) {
                    $q->orWhere('parsed_organization_id', $parsed->id);
                }
            })
            ->get();

        foreach ($contacts as $contact) {
            $channels = $this->channelsForContact((string) $contact->type);
            foreach ($channels as $channel) {
                StopListEntry::add($channel, (string) $contact->value, 'opted_out', null, "Отказ: {$source}");
            }
            $contact->update(['do_not_contact' => true]);
        }

        if (filled($clinic->phone)) {
            foreach (['sms', 'phone', 'whatsapp'] as $channel) {
                StopListEntry::add($channel, (string) $clinic->phone, 'opted_out', null, "Отказ: {$source}");
            }
        }
        if (filled($clinic->email)) {
            StopListEntry::add('email', (string) $clinic->email, 'opted_out', null, "Отказ: {$source}");
        }

        $clinic->update(['outreach_opt_out_at' => now()]);

        CampaignRecipient::query()
            ->where('clinic_id', $clinic->id)
            ->whereIn('status', ['queued', 'waiting'])
            ->update(['status' => 'skipped', 'error' => 'Клиника отказалась']);

        app(ClinicOutreachStatusResolver::class)->refresh($clinic);

        Audit::log('offers.opt_out', $clinic, ['source' => $source, 'offer_id' => $offer?->id]);
    }

    public function requestDeletion(
        Clinic $clinic,
        string $source,
        ?Offer $offer = null,
        ?string $comment = null,
        ?string $replyContact = null,
    ): DeletionRequest {
        $this->stop($clinic, $source, $offer);
        // Повторные нажатия и сообщения не плодят заявки: открытая заявка по клинике одна.
        $open = DeletionRequest::query()->where('clinic_id', $clinic->id)->where('status', 'pending')->first();
        if ($open !== null) {
            return $open;
        }
        $parsed = ParsedOrganization::query()->where('clinic_id', $clinic->id)->first();

        $request = DeletionRequest::query()->create([
            'clinic_id' => $clinic->id,
            'parsed_organization_id' => $parsed?->id,
            'offer_id' => $offer?->id,
            'clinic_name' => (string) $clinic->name,
            'source' => $source,
            'status' => 'pending',
            'comment' => filled($comment) ? Str::limit(trim((string) $comment), 500, '') : null,
            'reply_contact' => filled($replyContact) ? Str::limit(trim((string) $replyContact), 190, '') : null,
            'execute_after' => now()->addDays((int) config('outreach.deletion_grace_days', 3)),
        ]);

        if ($clinic->isOwnerless()) {
            $clinic->update([
                'hidden_reason' => Clinic::HIDDEN_BY_OWNER_REQUEST,
                'status' => 'hidden',
            ]);
        } else {
            $request->update([
                'result_note' => 'у клиники есть владелец — нужна проверка',
            ]);
            $title = 'Запрос на удаление клиники из каталога';
            $body = "«{$clinic->name}»: запрос на удаление (источник: {$source}).";
            User::query()->where('role', 'superadmin')->where('status', 'active')->get()->each(function (User $admin) use ($title, $body) {
                try {
                    $admin->notify(new SystemAlertNotification($title, $body));
                } catch (Throwable $e) {
                    Log::warning('offers.deletion_alert_failed', ['user' => $admin->id, 'error' => $e->getMessage()]);
                }
            });
        }

        return $request;
    }

    public function executeDeletion(DeletionRequest $request, ?User $by): void
    {
        $clinic = $request->clinic;
        if ($clinic === null || ! $clinic->isOwnerless()) {
            $request->update(['result_note' => $clinic === null ? 'клиника не найдена' : 'у клиники есть владелец — удаление вручную']);

            return;
        }

        DB::transaction(function () use ($request, $clinic, $by): void {
            $this->writeSuppressions($clinic);
            // Какая история мешает удалить карточку — пишем в заявку, чтобы администратор видел причину.
            $history = array_keys(array_filter([
                'записи' => $clinic->appointments()->exists(),
                'отзывы' => $clinic->reviews()->exists(),
                // Демо-заявки демо-кабинета КП — не история клиники.
                'заявки' => $clinic->leads()->where('source', '!=', DemoCabinetData::LEAD_SOURCE)->exists(),
                'платежи' => Payment::query()->where('clinic_id', $clinic->id)->exists(),
            ]));

            if ($history !== []) {
                $clinic->update([
                    'phone' => null,
                    'email' => null,
                    'website' => null,
                    'hidden_reason' => Clinic::HIDDEN_BY_OWNER_REQUEST,
                    'status' => 'hidden',
                ]);
                OrganizationContact::query()->where('clinic_id', $clinic->id)->delete();
                $request->update([
                    'status' => 'kept',
                    'executed_at' => now(),
                    'result_note' => 'оставлена скрытой: есть '.implode(', ', $history),
                ]);
                Audit::log('offers.deletion_executed', $request, ['by' => $by?->id, 'kept' => true]);

                return;
            }

            $parsed = ParsedOrganization::query()->where('clinic_id', $clinic->id)->get();
            OrganizationContact::query()
                ->where(fn ($q) => $q->where('clinic_id', $clinic->id)
                    ->orWhereIn('parsed_organization_id', $parsed->pluck('id')))
                ->delete();
            $clinic->leads()->where('source', DemoCabinetData::LEAD_SOURCE)->delete();
            Offer::query()->where('clinic_id', $clinic->id)->delete();
            foreach ($parsed as $row) {
                $row->delete();
            }
            $clinic->delete();

            $request->update([
                'status' => 'done',
                'executed_at' => now(),
                'result_note' => 'удалено',
                'clinic_id' => null,
            ]);
            Audit::log('offers.deletion_executed', $request, ['by' => $by?->id, 'kept' => false]);
        });
    }

    public function reject(DeletionRequest $request, ?User $by): void
    {
        $request->update(['status' => 'rejected', 'executed_at' => now(), 'result_note' => 'отклонено администратором']);
        Audit::log('offers.deletion_rejected', $request, ['by' => $by?->id]);
    }

    private function writeSuppressions(Clinic $clinic): void
    {
        $parsed = ParsedOrganization::query()->where('clinic_id', $clinic->id)->get();
        foreach ($parsed as $row) {
            if (filled($row->external_id)) {
                OutreachSuppression::add('yandex_id', (string) $row->external_id, 'owner_deletion');
            }
        }
        if (filled($clinic->yandex_org_id)) {
            OutreachSuppression::add('yandex_id', (string) $clinic->yandex_org_id, 'owner_deletion');
        }

        $phones = OrganizationContact::query()->where('clinic_id', $clinic->id)->where('type', 'phone')->pluck('value');
        if (filled($clinic->phone)) {
            $phones->push($clinic->phone);
        }
        foreach ($phones->filter()->unique() as $phone) {
            if (RussianPhone::isValid((string) $phone)) {
                OutreachSuppression::add('phone', RussianPhone::normalize((string) $phone), 'owner_deletion');
            }
        }

        if (filled($clinic->website)) {
            OutreachSuppression::add('domain', (string) $clinic->website, 'owner_deletion');
        }

        $contacts = OrganizationContact::query()->where('clinic_id', $clinic->id)->get();
        foreach ($contacts as $contact) {
            $kind = match ((string) $contact->type) {
                'telegram' => 'telegram',
                'vk' => 'vk',
                'max' => 'max',
                'email' => 'email',
                default => null,
            };
            if ($kind !== null) {
                OutreachSuppression::add($kind, (string) $contact->value, 'owner_deletion');
            }
        }
        if (filled($clinic->email)) {
            OutreachSuppression::add('email', (string) $clinic->email, 'owner_deletion');
        }
    }

    /** @return list<string> */
    private function channelsForContact(string $type): array
    {
        return match ($type) {
            'email' => ['email'],
            'phone' => ['sms', 'phone', 'whatsapp'],
            'telegram' => ['telegram'],
            'max' => ['max'],
            'vk' => ['vk'],
            'whatsapp' => ['whatsapp', 'sms', 'phone'],
            default => [],
        };
    }
}
