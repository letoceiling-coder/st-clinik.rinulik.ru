<?php

namespace App\Console\Commands;

use App\Models\AnalyticsEvent;
use App\Models\Appointment;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\Lead;
use App\Models\NotificationDelivery;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PrivacyPurgeCommand extends Command
{
    protected $signature = 'privacy:purge {--dry-run : Только подсчёт затронутых записей}';

    protected $description = 'Сроки хранения: обезличивание заявок и записей, удаление диалогов ассистента и аналитики';

    public function handle(): int
    {
        $config = config('retention');
        $enabled = (bool) ($config['enabled'] ?? false);
        $dryRun = ! $enabled || (bool) $this->option('dry-run');

        if (! $enabled) {
            $this->warn('PRIVACY_RETENTION_ENABLED=false — изменения не применяются, только подсчёт.');
        }

        $leadCutoff = now()->subMonths((int) ($config['leads_months'] ?? 12));
        $appointmentCutoff = now()->subMonths((int) ($config['appointments_months'] ?? 12));
        $assistantCutoff = now()->subDays((int) ($config['assistant_days'] ?? 90));
        $analyticsCutoff = now()->subMonths((int) ($config['analytics_months'] ?? 12));
        $deliveryCutoff = now()->subMonths((int) ($config['notification_deliveries_months'] ?? 12));

        $counts = [
            'leads' => $this->anonymizeLeads($leadCutoff, $dryRun),
            'appointments' => $this->anonymizeAppointments($appointmentCutoff, $dryRun),
            'assistant_conversations' => $this->purgeAssistant($assistantCutoff, $dryRun),
            'analytics_events' => $this->purgeAnalytics($analyticsCutoff, $dryRun),
            'notification_deliveries' => $this->purgeDeliveries($deliveryCutoff, $dryRun),
        ];

        foreach ($counts as $label => $count) {
            $prefix = $dryRun ? '[dry-run] ' : '';
            $this->line("{$prefix}{$label}: {$count}");
        }

        return self::SUCCESS;
    }

    private function anonymizeLeads(\DateTimeInterface $cutoff, bool $dryRun): int
    {
        $query = Lead::query()
            ->where('created_at', '<', $cutoff)
            ->where(function ($q): void {
                $q->where('name', '!=', 'Удалено')
                    ->orWhere('phone', '!=', '—')
                    ->orWhereNotNull('comment')
                    ->orWhereNotNull('ip_hash');
            });

        $count = (clone $query)->count();
        if ($count === 0 || $dryRun) {
            return $count;
        }

        $query->update([
            'name' => 'Удалено',
            'phone' => '—',
            'comment' => null,
            'ip_hash' => null,
        ]);

        return $count;
    }

    private function anonymizeAppointments(\DateTimeInterface $cutoff, bool $dryRun): int
    {
        $query = Appointment::query()
            ->where('starts_at', '<', $cutoff)
            ->where(function ($q): void {
                $q->where('patient_name', '!=', 'Удалено')
                    ->orWhere('patient_phone', '!=', '—')
                    ->orWhereNotNull('notes')
                    ->orWhereNotNull('ip_hash');
            });

        $count = (clone $query)->count();
        if ($count === 0 || $dryRun) {
            return $count;
        }

        $query->update([
            'patient_name' => 'Удалено',
            'patient_phone' => '—',
            'notes' => null,
            'ip_hash' => null,
        ]);

        return $count;
    }

    private function purgeAssistant(\DateTimeInterface $cutoff, bool $dryRun): int
    {
        $query = AssistantConversation::query()
            ->where(function ($q) use ($cutoff): void {
                $q->where('last_message_at', '<', $cutoff)
                    ->orWhere(fn ($inner) => $inner
                        ->whereNull('last_message_at')
                        ->where('created_at', '<', $cutoff));
            });

        $count = (clone $query)->count();
        if ($count === 0 || $dryRun) {
            return $count;
        }

        $query->orderBy('id')->chunkById(100, function ($conversations): void {
            $ids = $conversations->pluck('id')->all();
            AssistantMessage::query()->whereIn('assistant_conversation_id', $ids)->delete();
            AssistantConversation::query()->whereKey($ids)->delete();
        });

        return $count;
    }

    private function purgeAnalytics(\DateTimeInterface $cutoff, bool $dryRun): int
    {
        $query = AnalyticsEvent::query()->where('created_at', '<', $cutoff);
        $count = (clone $query)->count();
        if ($count === 0 || $dryRun) {
            return $count;
        }

        $query->delete();

        return $count;
    }

    private function purgeDeliveries(\DateTimeInterface $cutoff, bool $dryRun): int
    {
        $query = NotificationDelivery::query()->where('created_at', '<', $cutoff);
        $count = (clone $query)->count();
        if ($count === 0 || $dryRun) {
            return $count;
        }

        DB::table('notification_deliveries')->where('created_at', '<', $cutoff)->delete();

        return $count;
    }
}
