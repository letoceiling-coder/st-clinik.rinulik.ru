<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\City;
use App\Models\Clinic;
use App\Models\DeletionRequest;
use App\Models\OfferTemplate;
use App\Models\OrganizationContact;
use App\Models\ParsedOrganization;
use App\Models\User;
use App\Services\Offers\CampaignService;
use App\Services\Offers\ClinicOutreachStatusResolver;
use App\Services\Offers\OfferService;
use App\Services\Offers\OptOutService;
use App\Services\Parser\ParsedOrganizationImporter;
use App\Support\OutreachStatus;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ClinicOutreachStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'pai_test']);
    }

    public function test_unchecked_by_default(): void
    {
        $clinic = $this->importedClinic();
        $this->assertSame(OutreachStatus::UNCHECKED, $clinic->fresh()->outreach_status);
    }

    public function test_no_contacts_after_checked_presence_all_false(): void
    {
        $clinic = $this->importedClinic();
        $this->phoneContact($clinic, '+79001111111', ['telegram' => false, 'whatsapp' => false, 'max' => false]);
        app(ClinicOutreachStatusResolver::class)->refresh($clinic);
        $this->assertSame(OutreachStatus::NO_CONTACTS, $clinic->fresh()->outreach_status);
    }

    public function test_partially_checked_phone_stays_unchecked(): void
    {
        $clinic = $this->importedClinic();
        $clinic->forceFill(['phone' => null])->saveQuietly();
        $this->phoneContact($clinic, '+79001111111', ['telegram' => false]);
        app(ClinicOutreachStatusResolver::class)->refresh($clinic);
        $this->assertSame(OutreachStatus::UNCHECKED, $clinic->fresh()->outreach_status);
    }

    public function test_only_landline_means_no_contacts(): void
    {
        $clinic = $this->importedClinic();
        $clinic->forceFill(['phone' => '+78612000000', 'email' => null])->saveQuietly();
        OrganizationContact::query()->where('clinic_id', $clinic->id)->delete();
        OrganizationContact::query()->create(['clinic_id' => $clinic->id, 'type' => 'phone', 'value' => '+78612000000']);
        app(ClinicOutreachStatusResolver::class)->refresh($clinic);
        $this->assertSame(OutreachStatus::NO_CONTACTS, $clinic->fresh()->outreach_status);
    }

    public function test_ready_with_telegram_presence_true(): void
    {
        $clinic = $this->importedClinic();
        $this->phoneContact($clinic, '+79001111111', ['telegram' => true]);
        app(ClinicOutreachStatusResolver::class)->refresh($clinic);
        $this->assertSame(OutreachStatus::READY, $clinic->fresh()->outreach_status);
    }

    public function test_queued_when_chain_campaign_running_and_nothing_sent(): void
    {
        $clinic = $this->importedClinic();
        $this->phoneContact($clinic, '+79001111111', ['telegram' => true]);
        $campaign = $this->chainCampaign([$clinic->id]);
        app(CampaignService::class)->build($campaign, null);
        $campaign->update(['status' => 'running', 'started_at' => now()]);
        app(ClinicOutreachStatusResolver::class)->refresh($clinic);
        $this->assertSame(OutreachStatus::QUEUED, $clinic->fresh()->outreach_status);
    }

    public function test_sent_delivered_read_transitions(): void
    {
        $clinic = $this->importedClinic();
        $recipient = $this->sentRecipient($clinic);
        app(ClinicOutreachStatusResolver::class)->refresh($clinic);
        $this->assertSame(OutreachStatus::SENT, $clinic->fresh()->outreach_status);

        $recipient->update(['delivered_at' => now()]);
        $this->assertSame(OutreachStatus::DELIVERED, $clinic->fresh()->outreach_status);

        $recipient->update(['opened_at' => now()]);
        $this->assertSame(OutreachStatus::READ, $clinic->fresh()->outreach_status);
    }

    public function test_no_answer_after_seventy_two_hours_via_command(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-26 12:00', 'Europe/Moscow'));
        $clinic = $this->importedClinic();
        $recipient = $this->sentRecipient($clinic);
        $recipient->update([
            'sent_at' => now()->subHours(73),
            'status' => 'sent',
        ]);
        $this->artisan('outreach:refresh-statuses', ['--clinic' => [$clinic->id]])->assertSuccessful();
        $this->assertSame(OutreachStatus::NO_ANSWER, $clinic->fresh()->outreach_status);
        Carbon::setTestNow();
    }

    public function test_replied_on_chat_replied_at(): void
    {
        $clinic = $this->importedClinic();
        $recipient = $this->sentRecipient($clinic);
        $recipient->update(['chat_replied_at' => now()]);
        $this->assertSame(OutreachStatus::REPLIED, $clinic->fresh()->outreach_status);
    }

    public function test_interested_on_clicked_at(): void
    {
        $clinic = $this->importedClinic();
        $recipient = $this->sentRecipient($clinic);
        $recipient->update(['clicked_at' => now()]);
        $this->assertSame(OutreachStatus::INTERESTED, $clinic->fresh()->outreach_status);
    }

    public function test_refused_on_opt_out(): void
    {
        $clinic = $this->importedClinic();
        app(OptOutService::class)->stop($clinic, 'test');
        $this->assertSame(OutreachStatus::REFUSED, $clinic->fresh()->outreach_status);
    }

    public function test_connected_when_clinic_gets_owner(): void
    {
        $clinic = $this->importedClinic();
        $user = User::factory()->create();
        $clinic->organization->update(['owner_id' => $user->id]);
        $this->assertSame(OutreachStatus::CONNECTED, $clinic->fresh()->outreach_status);
    }

    public function test_data_deleted_for_kept_deletion_request(): void
    {
        $clinic = $this->importedClinic();
        DeletionRequest::query()->create([
            'clinic_id' => $clinic->id,
            'clinic_name' => $clinic->name,
            'source' => 'test',
            'status' => 'kept',
            'execute_after' => now(),
            'executed_at' => now(),
        ]);
        app(ClinicOutreachStatusResolver::class)->refresh($clinic);
        $this->assertSame(OutreachStatus::DATA_DELETED, $clinic->fresh()->outreach_status);
    }

    public function test_error_when_only_failed(): void
    {
        $clinic = $this->importedClinic();
        $campaign = $this->chainCampaign([$clinic->id]);
        $offer = app(OfferService::class)->createFor($clinic, OfferTemplate::factory()->create());
        CampaignRecipient::query()->create([
            'campaign_id' => $campaign->id,
            'offer_id' => $offer->id,
            'clinic_id' => $clinic->id,
            'channel' => 'telegram',
            'contact' => '+79001111111',
            'status' => 'failed',
            'error' => 'test',
        ]);
        app(ClinicOutreachStatusResolver::class)->refresh($clinic);
        $this->assertSame(OutreachStatus::ERROR, $clinic->fresh()->outreach_status);
    }

    public function test_observer_updates_when_campaign_recipient_changes(): void
    {
        $clinic = $this->importedClinic();
        $this->assertSame(OutreachStatus::UNCHECKED, $clinic->fresh()->outreach_status);
        $recipient = $this->sentRecipient($clinic);
        $recipient->update(['delivered_at' => now()]);
        $this->assertSame(OutreachStatus::DELIVERED, $clinic->fresh()->outreach_status);
    }

    /** @param  list<int>  $clinicIds */
    private function chainCampaign(array $clinicIds): Campaign
    {
        return Campaign::query()->create([
            'name' => 'outreach-status-test',
            'offer_template_id' => OfferTemplate::factory()->create()->id,
            'channels' => ['telegram'],
            'filters' => ['ids' => $clinicIds],
            'strategy' => 'chain',
            'status' => 'draft',
            'created_by' => User::factory()->create()->id,
        ]);
    }

    private function importedClinic(): Clinic
    {
        $parsed = ParsedOrganization::factory()->create([
            'city_id' => (int) City::query()->where('name', 'Краснодар')->value('id'),
        ]);

        return app(ParsedOrganizationImporter::class)->import($parsed, null, false);
    }

    private function sentRecipient(Clinic $clinic): CampaignRecipient
    {
        $campaign = $this->chainCampaign([$clinic->id]);
        $campaign->update(['status' => 'running', 'started_at' => now()]);
        $offer = app(OfferService::class)->createFor($clinic, OfferTemplate::factory()->create());

        return CampaignRecipient::query()->create([
            'campaign_id' => $campaign->id,
            'offer_id' => $offer->id,
            'clinic_id' => $clinic->id,
            'channel' => 'telegram',
            'contact' => '+79001111111',
            'status' => 'sent',
            'sent_at' => now(),
        ]);
    }

    /** @param  array{telegram?: bool, whatsapp?: bool, max?: bool}  $presence */
    private function phoneContact(Clinic $clinic, string $phone, array $presence): void
    {
        $payload = [];
        $checked = now()->toIso8601String();
        foreach (['telegram', 'whatsapp', 'max'] as $channel) {
            if (array_key_exists($channel, $presence)) {
                $payload[$channel] = ['exists' => $presence[$channel], 'checked_at' => $checked];
            }
        }
        OrganizationContact::query()->create([
            'clinic_id' => $clinic->id,
            'type' => 'phone',
            'value' => $phone,
            'presence' => $payload,
        ]);
    }
}
