<?php

namespace Tests\Feature;

use App\Models\AnalyticsEvent;
use App\Models\Appointment;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\City;
use App\Models\Clinic;
use App\Models\Lead;
use App\Models\NotificationDelivery;
use App\Models\Organization;
use App\Models\User;
use App\Support\NotificationEvents;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Tests\TestCase;

class PrivacyPurgeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
    }

    public function test_purge_dry_run_when_retention_disabled(): void
    {
        Config::set('retention.enabled', false);

        $clinic = $this->clinic();
        Lead::query()->create([
            'clinic_id' => $clinic->id,
            'name' => 'Иван',
            'phone' => '+79001112233',
            'status' => 'new',
            'consent_at' => now()->subMonths(13),
            'created_at' => now()->subMonths(13),
        ]);

        $this->artisan('privacy:purge')->assertSuccessful();
        $this->assertDatabaseHas('leads', ['name' => 'Иван']);
    }

    public function test_purge_anonymizes_and_deletes_when_enabled(): void
    {
        Config::set('retention.enabled', true);

        $clinic = $this->clinic();
        $oldLead = Lead::query()->create([
            'clinic_id' => $clinic->id,
            'name' => 'Иван',
            'phone' => '+79001112233',
            'comment' => 'текст',
            'ip_hash' => hash('sha256', '1'),
            'status' => 'new',
            'consent_at' => now()->subMonths(13),
            'created_at' => now()->subMonths(13),
        ]);

        $appointment = Appointment::query()->create([
            'clinic_id' => $clinic->id,
            'patient_name' => 'Мария',
            'patient_phone' => '+79004445566',
            'notes' => 'заметка',
            'ip_hash' => hash('sha256', '2'),
            'status' => 'completed',
            'source' => 'online',
            'starts_at' => now()->subMonths(13),
            'ends_at' => now()->subMonths(13)->addHour(),
        ]);

        $conversation = AssistantConversation::query()->create([
            'public_id' => (string) Str::uuid(),
            'channel' => 'web',
            'last_message_at' => now()->subDays(100),
            'created_at' => now()->subDays(100),
        ]);
        AssistantMessage::query()->create([
            'assistant_conversation_id' => $conversation->id,
            'role' => 'user',
            'content' => 'привет',
            'created_at' => now()->subDays(100),
        ]);

        AnalyticsEvent::query()->create([
            'event' => AnalyticsEvent::EVENT_SEARCH,
            'created_at' => now()->subMonths(13),
        ]);

        $user = User::factory()->create();
        NotificationDelivery::query()->create([
            'user_id' => $user->id,
            'channel' => 'email',
            'event_key' => NotificationEvents::APPOINTMENT_CONFIRMED,
            'status' => NotificationDelivery::STATUS_SENT,
            'created_at' => now()->subMonths(13),
        ]);

        $this->artisan('privacy:purge')->assertSuccessful();

        $oldLead->refresh();
        $this->assertSame('Удалено', $oldLead->name);
        $this->assertSame('—', $oldLead->phone);

        $appointment->refresh();
        $this->assertSame('Удалено', $appointment->patient_name);
        $this->assertNotNull($appointment->clinic_id);

        $this->assertDatabaseMissing('assistant_conversations', ['id' => $conversation->id]);
        $this->assertDatabaseMissing('analytics_events', ['event' => AnalyticsEvent::EVENT_SEARCH]);
        $this->assertDatabaseMissing('notification_deliveries', ['user_id' => $user->id]);
    }

    public function test_purge_dry_run_option_leaves_data_intact_when_enabled(): void
    {
        Config::set('retention.enabled', true);

        $clinic = $this->clinic();
        Lead::query()->create([
            'clinic_id' => $clinic->id,
            'name' => 'Пётр',
            'phone' => '+79007778899',
            'status' => 'new',
            'consent_at' => now()->subMonths(13),
            'created_at' => now()->subMonths(13),
        ]);

        $this->artisan('privacy:purge', ['--dry-run' => true])->assertSuccessful();
        $this->assertDatabaseHas('leads', ['name' => 'Пётр']);
    }

    private function clinic(): Clinic
    {
        $owner = User::factory()->create();
        $owner->forceFill(['role' => 'clinic_owner', 'status' => 'active'])->save();
        $org = Organization::create(['owner_id' => $owner->id, 'name' => 'Org purge']);

        return Clinic::create([
            'organization_id' => $org->id,
            'city_id' => City::query()->firstOrFail()->id,
            'name' => 'Клиника purge',
            'slug' => 'purge-clinic-'.uniqid(),
            'address' => 'Тест',
            'status' => 'published',
            'is_24_7' => false,
        ]);
    }
}
