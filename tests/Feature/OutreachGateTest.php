<?php

namespace Tests\Feature;

use App\Exceptions\OutreachBlockedException;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\City;
use App\Models\Offer;
use App\Models\OfferTemplate;
use App\Models\OrganizationContact;
use App\Models\ParsedOrganization;
use App\Models\User;
use App\Services\Offers\CampaignService;
use App\Services\Offers\OfferService;
use App\Services\Offers\OfferSettings;
use App\Services\Offers\OutreachGate;
use App\Services\Parser\ParsedOrganizationImporter;
use App\Services\Parser\ParserMessengerClient;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class OutreachGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
    }

    public function test_default_test_mode_blocks_telegram_without_http(): void
    {
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'pai_test']);

        $this->expectException(OutreachBlockedException::class);
        try {
            app(ParserMessengerClient::class)->sendTelegram('+79890000000', 'text', 'cr:1');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_formatted_test_phone_allows_telegram_send_to_normalized_number(): void
    {
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'pai_test']);
        $settings = app(OfferSettings::class);
        $all = $settings->all();
        $all['gate'] = ['mode' => 'test', 'test_recipients' => ['8 (989) 000-00-00']];
        $settings->save($all);

        Http::fake(['https://parser.test/api/v1/telegram/messages' => Http::response(['sentId' => 's1'], 201)]);

        app(ParserMessengerClient::class)->sendTelegram('+79890000000', 'text', 'cr:1');

        Http::assertSent(fn ($r) => $r->url() === 'https://parser.test/api/v1/telegram/messages');
        $this->assertTrue(app(OutreachGate::class)->isTestRecipient('telegram', '+79890000000'));
    }

    public function test_off_mode_blocks_even_test_recipients(): void
    {
        $this->saveGate('off', ['admin@test.local']);
        $gate = app(OutreachGate::class);

        $this->expectException(OutreachBlockedException::class);
        $gate->assertCanSend('email', 'admin@test.local', true);
    }

    public function test_live_mode_allows_non_test_recipient(): void
    {
        $this->saveGate('live', []);
        app(OutreachGate::class)->assertCanSend('email', 'clinic@example.com');
        $this->addToAssertionCount(1);
    }

    public function test_is_test_flag_blocks_non_test_recipient_in_live_mode(): void
    {
        $this->saveGate('live', []);
        $gate = app(OutreachGate::class);

        $this->expectException(OutreachBlockedException::class);
        $gate->assertCanSend('email', 'stranger@example.com', true);
    }

    public function test_deliver_marks_recipient_skipped_when_blocked(): void
    {
        Mail::fake();
        config(['mail.mailers.offers.host' => 'smtp.test']);
        $recipient = $this->queuedEmailRecipient('blocked@example.com');
        app(CampaignService::class)->deliver($recipient);

        $recipient->refresh();
        $this->assertSame('skipped', $recipient->status);
        $this->assertStringContainsString('Отправка заблокирована', (string) $recipient->error);
    }

    public function test_non_superadmin_cannot_set_live_mode(): void
    {
        $user = User::factory()->create(['role' => 'sales_manager', 'status' => 'active']);
        $superadmin = $this->superadmin();

        $this->actingAs($superadmin)->put('/admin/offers/settings', $this->settingsPayload(['gate' => ['mode' => 'test', 'test_recipients' => '']]))
            ->assertRedirect();

        $this->actingAs($user)->put('/admin/offers/settings', $this->settingsPayload(['gate' => ['mode' => 'live', 'test_recipients' => '']]))
            ->assertForbidden();
    }

    public function test_audit_written_when_gate_mode_changes(): void
    {
        $superadmin = $this->superadmin();
        $this->actingAs($superadmin)->put('/admin/offers/settings', $this->settingsPayload(['gate' => ['mode' => 'off', 'test_recipients' => '']]))
            ->assertRedirect();

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'offers.gate_mode_changed',
            'user_id' => $superadmin->id,
        ]);
    }

    /** @param  list<string>  $recipients */
    private function saveGate(string $mode, array $recipients): void
    {
        $settings = app(OfferSettings::class);
        $all = $settings->all();
        $all['gate'] = ['mode' => $mode, 'test_recipients' => $recipients];
        $settings->save($all);
    }

    private function queuedEmailRecipient(string $email): CampaignRecipient
    {
        $offer = $this->offer();
        $campaign = Campaign::query()->create([
            'offer_template_id' => $offer->templateVersion->offer_template_id,
            'name' => 't',
            'channels' => ['email'],
            'status' => 'running',
            'created_by' => User::factory()->create()->id,
            'started_at' => now(),
        ]);

        return CampaignRecipient::query()->create([
            'campaign_id' => $campaign->id,
            'offer_id' => $offer->id,
            'clinic_id' => $offer->clinic_id,
            'channel' => 'email',
            'contact' => $email,
            'status' => 'queued',
        ]);
    }

    private function offer(): Offer
    {
        $parsed = ParsedOrganization::factory()->create(['city_id' => (int) City::query()->where('name', 'Краснодар')->value('id')]);
        $clinic = app(ParsedOrganizationImporter::class)->import($parsed, null, false);
        OrganizationContact::query()->create([
            'parsed_organization_id' => $parsed->id,
            'clinic_id' => $clinic->id,
            'type' => 'email',
            'value' => 'clinic@example.com',
        ]);

        return app(OfferService::class)->createFor($clinic, OfferTemplate::factory()->create());
    }

    /** @param  array<string, mixed>  $overrides */
    private function settingsPayload(array $overrides = []): array
    {
        $settings = app(OfferSettings::class)->all();
        $gate = $overrides['gate'] ?? ['mode' => $settings['gate']['mode'], 'test_recipients' => implode("\n", $settings['gate']['test_recipients'])];

        return [
            'offer_expires_days' => $settings['offer_expires_days'],
            'demo' => $settings['demo'],
            'rules' => $settings['rules'],
            'manager' => $settings['manager'],
            'ai' => $settings['ai'],
            'gate' => $gate,
        ];
    }

    private function superadmin(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => 'superadmin', 'status' => 'active'])->save();

        return $user;
    }
}
