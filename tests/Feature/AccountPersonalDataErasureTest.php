<?php

namespace Tests\Feature;

use App\Models\AnalyticsEvent;
use App\Models\Appointment;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\City;
use App\Models\Clinic;
use App\Models\Lead;
use App\Models\MaxUser;
use App\Models\Organization;
use App\Models\User;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AccountPersonalDataErasureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
    }

    public function test_account_deletion_anonymizes_leads_appointments_and_removes_assistant_data(): void
    {
        $user = User::factory()->create([
            'role' => 'user',
            'status' => 'active',
            'password' => bcrypt('Password1'),
            'phone' => '+79001234567',
        ]);

        $clinic = $this->clinic();

        $lead = Lead::query()->create([
            'user_id' => $user->id,
            'clinic_id' => $clinic->id,
            'name' => $user->name,
            'phone' => '+79001234567',
            'comment' => 'Болит зуб',
            'ip_hash' => hash('sha256', '1.2.3.4'),
            'status' => 'confirmed',
            'consent_at' => now(),
        ]);

        $appointment = Appointment::query()->create([
            'user_id' => $user->id,
            'clinic_id' => $clinic->id,
            'patient_name' => $user->name,
            'patient_phone' => '+79001234567',
            'notes' => 'Чувствительность',
            'ip_hash' => hash('sha256', '5.6.7.8'),
            'status' => 'confirmed',
            'source' => 'online',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHour(),
        ]);

        $conversation = AssistantConversation::query()->create([
            'public_id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'channel' => 'web',
            'ip_hash' => hash('sha256', '9.9.9.9'),
            'last_message_at' => now(),
        ]);
        AssistantMessage::query()->create([
            'assistant_conversation_id' => $conversation->id,
            'role' => 'user',
            'content' => 'Запишите к стоматологу',
            'created_at' => now(),
        ]);

        MaxUser::query()->create([
            'max_user_id' => 'max-'.uniqid(),
            'user_id' => $user->id,
            'chat_id' => '1',
        ]);

        AnalyticsEvent::query()->create([
            'user_id' => $user->id,
            'event' => AnalyticsEvent::EVENT_PAGE_VIEW,
            'created_at' => now(),
        ]);

        $this->actingAs($user)->delete(route('account.destroy'), [
            'password' => 'Password1',
        ])->assertRedirect('/');

        $this->assertDatabaseMissing('users', ['id' => $user->id]);

        $lead->refresh();
        $this->assertSame('Удалено', $lead->name);
        $this->assertSame('—', $lead->phone);
        $this->assertNull($lead->comment);
        $this->assertNull($lead->user_id);
        $this->assertSame('cancelled', $lead->status);

        $appointment->refresh();
        $this->assertSame('Удалено', $appointment->patient_name);
        $this->assertSame('—', $appointment->patient_phone);
        $this->assertNull($appointment->notes);
        $this->assertNull($appointment->user_id);
        $this->assertSame('cancelled', $appointment->status);
        $this->assertNotNull($appointment->clinic_id);

        $this->assertDatabaseMissing('assistant_conversations', ['id' => $conversation->id]);
        $this->assertDatabaseMissing('assistant_messages', ['assistant_conversation_id' => $conversation->id]);
        $this->assertDatabaseMissing('max_users', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('analytics_events', ['user_id' => $user->id]);
    }

    private function clinic(): Clinic
    {
        $owner = User::factory()->create();
        $owner->forceFill(['role' => 'clinic_owner', 'status' => 'active'])->save();
        $org = Organization::create(['owner_id' => $owner->id, 'name' => 'Org erase']);

        return Clinic::create([
            'organization_id' => $org->id,
            'city_id' => City::query()->firstOrFail()->id,
            'name' => 'Клиника erase',
            'slug' => 'erase-clinic-'.uniqid(),
            'address' => 'Тест',
            'status' => 'published',
            'is_24_7' => false,
        ]);
    }
}
