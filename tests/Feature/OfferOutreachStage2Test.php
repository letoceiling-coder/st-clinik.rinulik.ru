<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\City;
use App\Models\Offer;
use App\Models\OfferTemplate;
use App\Models\OfferTemplateVersion;
use App\Models\OrganizationContact;
use App\Models\OutreachMessage;
use App\Models\OutreachSuppression;
use App\Models\ParsedOrganization;
use App\Models\ParserEvent;
use App\Models\User;
use App\Services\Offers\MessengerEventHandler;
use App\Services\Offers\MessengerOfferSender;
use App\Services\Offers\OfferDispatchService;
use App\Services\Offers\OfferService;
use App\Services\Offers\OptOutService;
use App\Services\Parser\ParsedOrganizationImporter;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class OfferOutreachStage2Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
    }

    public function test_snapshot_includes_channel_texts_and_compose_appends_stop_once(): void
    {
        $offer = $this->draftOffer();
        $this->assertArrayHasKey('telegram', $offer->snapshot);
        $this->assertArrayHasKey('email_preheader', $offer->snapshot);
        $text = app(MessengerOfferSender::class)->composeText($offer, null, 'telegram');
        $stop = route('offer.stop', ['code' => $offer->short_code]);
        $this->assertSame(1, substr_count($text, $stop));
    }

    public function test_template_save_rejects_telegram_over_limit(): void
    {
        $admin = $this->superadmin();
        $template = OfferTemplate::factory()->create();
        $version = $template->latestVersion;
        $payload = $version->only(OfferTemplateVersion::CONTENT_FIELDS);
        $payload['telegram_text'] = str_repeat('А', 3800).'{org.name}{city}{offer_link}{demo_link}';

        $response = $this->actingAs($admin)->put(route('admin.offers.templates.update', $template), [
            'name' => $template->name,
            'is_active' => true,
            ...$payload,
        ]);

        $response->assertSessionHasErrors('telegram_text');
    }

    public function test_public_stop_and_delete_ownerless(): void
    {
        $offer = $this->draftOffer();
        $this->get(route('offer.stop', ['code' => $offer->short_code]))->assertOk();

        $this->post(route('offer.stop.submit', ['code' => $offer->short_code]), ['action' => 'stop'])
            ->assertRedirect();
        $offer->clinic->refresh();
        $this->assertNotNull($offer->clinic->outreach_opt_out_at);

        $this->expectException(RuntimeException::class);
        app(OfferDispatchService::class)->send($offer->fresh(), 'email', $this->superadmin());
    }

    public function test_delete_request_hides_ownerless_clinic(): void
    {
        $offer = $this->draftOffer();
        $this->post(route('offer.delete.submit', ['code' => $offer->short_code]), [
            'action' => 'delete',
            'confirm' => '1',
        ])->assertRedirect();
        $offer->clinic->refresh();
        $this->assertSame('hidden', $offer->clinic->status);
        $this->assertSame('owner_request', $offer->clinic->hidden_reason);
        $this->assertDatabaseHas('deletion_requests', ['clinic_id' => $offer->clinic_id, 'status' => 'pending']);
    }

    public function test_execute_deletion_removes_clinic_without_history(): void
    {
        $offer = $this->draftOffer();
        $yandexId = (string) $offer->clinic->yandex_org_id;
        $clinicId = $offer->clinic_id;
        $request = app(OptOutService::class)->requestDeletion($offer->clinic, 'link', $offer, null, null);
        app(OptOutService::class)->executeDeletion($request, $this->superadmin());
        $request->refresh();
        $this->assertSame('done', $request->status, 'status='.$request->status.' note='.($request->result_note ?? '-'));
        $this->assertDatabaseMissing('clinics', ['id' => $clinicId]);
        $this->assertTrue(OutreachSuppression::blocks('yandex_id', $yandexId));
    }

    public function test_chat_delete_keyword_creates_deletion_request(): void
    {
        $offer = $this->draftOffer();
        $campaign = Campaign::query()->create([
            'name' => 'test',
            'offer_template_id' => $offer->templateVersion?->offer_template_id,
            'status' => 'direct',
            'channels' => ['telegram'],
            'created_by' => $this->superadmin()->id,
        ]);
        $recipient = CampaignRecipient::query()->create([
            'campaign_id' => $campaign->id,
            'clinic_id' => $offer->clinic_id,
            'offer_id' => $offer->id,
            'channel' => 'telegram',
            'contact' => '@clinic',
            'status' => 'sent',
            'sent_at' => now(),
        ]);
        OutreachMessage::query()->create([
            'campaign_recipient_id' => $recipient->id,
            'offer_id' => $offer->id,
            'clinic_id' => $offer->clinic_id,
            'channel' => 'telegram',
            'direction' => 'out',
            'text' => 'test',
            'status' => 'sent',
        ]);
        $event = ParserEvent::query()->create([
            'event_id' => 'del1',
            'type' => 'message.reply',
            'source' => 'webhook',
            'payload' => [
                'type' => 'message.reply',
                'data' => [
                    'message' => ['id' => '9', 'text' => 'Удалите нас', 'outgoing' => false],
                    'inReplyTo' => ['clientRef' => 'cr:'.$recipient->id],
                ],
            ],
        ]);
        app(MessengerEventHandler::class)->handle($event);
        $this->assertDatabaseHas('deletion_requests', ['source' => 'chat', 'clinic_id' => $offer->clinic_id]);
    }

    public function test_admin_deletions_page_and_inbound_sender(): void
    {
        $this->actingAs($this->superadmin())->get(route('admin.offers.deletions.index'))->assertOk();
        $offer = $this->draftOffer();
        $out = OutreachMessage::query()->create([
            'offer_id' => $offer->id,
            'clinic_id' => $offer->clinic_id,
            'channel' => 'telegram',
            'direction' => 'out',
            'text' => 't',
            'status' => 'sent',
            'is_test' => true,
        ]);
        $event = ParserEvent::query()->create([
            'event_id' => 'in-sender',
            'type' => 'message.reply',
            'source' => 'webhook',
            'payload' => [
                'type' => 'message.reply',
                'data' => [
                    'message' => ['id' => '3', 'text' => 'Hi', 'outgoing' => false, 'from' => ['username' => 'clinicuser']],
                    'inReplyTo' => ['clientRef' => 'test:'.$out->id],
                ],
            ],
        ]);
        app(MessengerEventHandler::class)->handle($event);
        $this->assertDatabaseHas('outreach_messages', ['direction' => 'in', 'recipient' => '@clinicuser']);
    }

    private function superadmin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['role' => 'superadmin', 'status' => 'active'])->save();

        return $admin;
    }

    private function draftOffer(): Offer
    {
        // Как в соседних тестах: импорт требует город из справочника (FoundationSeeder).
        $parsed = ParsedOrganization::factory()->create(['city_id' => (int) City::query()->where('name', 'Краснодар')->value('id')]);
        $clinic = app(ParsedOrganizationImporter::class)->import($parsed, null, false);
        OrganizationContact::query()->create([
            'clinic_id' => $clinic->id,
            'parsed_organization_id' => $parsed->id,
            'type' => 'email',
            'value' => 'clinic'.uniqid().'@example.com',
        ]);

        return app(OfferService::class)->createFor($clinic, OfferTemplate::factory()->create());
    }
}
