<?php

namespace App\Services\Offers;

use App\Models\OutreachReplyDraft;
use App\Models\User;
use App\Models\UserNotification;
use App\Notifications\SystemAlertNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/** Сообщает операторам, что клиника в диалоге ждёт человека. */
class OperatorAlert
{
    public function __construct(private readonly OfferSettings $settings) {}

    public function send(OutreachReplyDraft $draft, string $reason): void
    {
        $recipient = $draft->campaignRecipient()->with(['clinic:id,name', 'offer:id,created_by'])->first();
        $title = 'Клиника ждёт ответа оператора';
        $body = ($recipient?->clinic?->name ?? 'Клиника').': '.$reason.'. «'
            .Str::limit(trim((string) $draft->inbound?->text), 200, '…').'»';
        $url = route('crm.dialogs');

        $users = User::query()
            ->where('status', 'active')
            ->where(fn ($q) => $q->where('role', 'superadmin')->orWhere('id', (int) $recipient?->offer?->created_by))
            ->get();

        foreach ($users as $user) {
            UserNotification::query()->create([
                'user_id' => $user->id,
                'type' => 'offer_dialog_operator',
                'title' => $title,
                'body' => $body,
                'url' => $url,
            ]);
        }

        // MAX и почта недоступны — не повод терять черновик: уведомление в кабинете уже создано.
        try {
            foreach ($users->where('role', 'superadmin') as $admin) {
                $admin->notify(new SystemAlertNotification($title, $body, '/crm/dialogs', 'Открыть диалоги'));
            }

            $email = $this->settings->manager()['email'];
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                Mail::raw("{$body}\n\n{$url}", fn ($m) => $m->to($email)->subject($title));
            }
        } catch (Throwable $e) {
            Log::warning('outreach.operator_alert_failed', ['draft_id' => $draft->id, 'error' => $e->getMessage()]);
        }
    }
}
