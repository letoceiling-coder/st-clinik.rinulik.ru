<?php

namespace App\Console\Commands;

use App\Models\Appointment;
use App\Models\Review;
use App\Notifications\AppointmentStatusNotification;
use App\Services\Notifications\NotificationDispatcher;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * «Как прошёл приём?»: через несколько часов после приёма — просьба оценить визит, через 3 дня — одно напоминание.
 * Только пациентам с аккаунтом и только если отзыва об этой клинике после визита ещё нет.
 */
class SendReviewRequests extends Command
{
    protected $signature = 'notifications:review-requests';

    protected $description = 'Просьба оставить отзыв после приёма и одно напоминание';

    /** Сколько часов ждать после начала приёма. */
    private const AFTER_HOURS = 3;

    /** Через сколько дней напомнить. */
    private const REMIND_AFTER_DAYS = 3;

    /** Старше — уже не просим: человек плохо помнит визит. */
    private const MAX_AGE_DAYS = 14;

    public function handle(NotificationDispatcher $dispatcher): int
    {
        $sent = 0;

        $this->due()->whereNull('review_requested_at')
            ->where('starts_at', '<=', now()->subHours(self::AFTER_HOURS))
            ->chunkById(100, function ($appointments) use ($dispatcher, &$sent): void {
                foreach ($appointments as $appointment) {
                    $appointment->forceFill(['review_requested_at' => now()])->save();
                    if (! $this->alreadyReviewed($appointment)) {
                        $dispatcher->send($appointment->user, $appointment, AppointmentStatusNotification::forReviewRequest($appointment));
                        $sent++;
                    }
                }
            });

        $this->due()->whereNotNull('review_requested_at')->whereNull('review_reminded_at')
            ->where('review_requested_at', '<=', now()->subDays(self::REMIND_AFTER_DAYS))
            ->chunkById(100, function ($appointments) use ($dispatcher, &$sent): void {
                foreach ($appointments as $appointment) {
                    $appointment->forceFill(['review_reminded_at' => now()])->save();
                    if (! $this->alreadyReviewed($appointment)) {
                        $dispatcher->send($appointment->user, $appointment, AppointmentStatusNotification::forReviewRequest($appointment, reminder: true));
                        $sent++;
                    }
                }
            });

        $this->info("Review requests sent: {$sent}");

        return self::SUCCESS;
    }

    /** @return Builder<Appointment> */
    private function due()
    {
        return Appointment::query()
            ->where('status', 'completed')
            ->whereNotNull('user_id')
            ->whereHas('user')
            ->where('starts_at', '>=', now()->subDays(self::MAX_AGE_DAYS))
            ->with(['clinic', 'doctor', 'user']);
    }

    private function alreadyReviewed(Appointment $appointment): bool
    {
        return Review::query()
            ->where('user_id', $appointment->user_id)
            ->where('clinic_id', $appointment->clinic_id)
            ->where('created_at', '>=', $appointment->starts_at->copy()->subDay())
            ->exists();
    }
}
