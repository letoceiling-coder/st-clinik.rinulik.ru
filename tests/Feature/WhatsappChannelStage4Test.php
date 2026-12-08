<?php

namespace Tests\Feature;

use App\Exceptions\OutreachBlockedException;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\City;
use App\Models\Offer;
use App\Models\OfferTemplate;
use App\Models\OrganizationContact;
use App\Models\OutreachMessage;
use App\Models\ParsedOrganization;
use App\Models\ParserEvent;
use App\Models\StopListEntry;
use App\Models\User;
use App\Services\Offers\MessengerEventHandler;
use App\Services\Offers\MessengerOfferSender;
use App\Services\Offers\OfferService;
use App\Services\Offers\OfferSettings;
use App\Services\Parser\ParsedOrganizationImporter;
use App\Services\Parser\ParserMessengerClient;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\SetsOutreachGateLive;
use Tests\TestCase;

class WhatsappChannelStage4Test extends TestCase
{
    use RefreshDatabase;
    use SetsOutreachGateLive;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'pai_test']);
    }

    public function test_send_whatsapp_blocked_by_gate_for_non_allowlisted_number(): void
    {
        $settings = app(OfferSettings::class);
        $all = $settings->all();
        $all['gate'] = ['mode' => 'test', 'test_recipients' => ['+79001112233']];
        $settings->save($all);

        $this->expectException(OutreachBlockedException::class);
        try {
            app(ParserMessengerClient::class)->sendWhatsapp('wa1', '+79009998877', 't', 'cr:1');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_send_whatsapp_allowed_for_allowlisted_test_client_ref(): void
    {
        $settings = app(OfferSettings::class);
        $all = $settings->all();
        $all['gate'] = ['mode' => 'test', 'test_recipients' => ['+79001112233']];
        $settings->save($all);

        Http::fake([
            'https://parser.test/api/v1/whatsapp/profiles/wa1/messages' => Http::response([
                'profileId' => 'wa1',
                'jid' => '79001112233@s.whatsapp.net',
                'messageIds' => ['msg-wa-1'],
            ], 201),
        ]);

        app(ParserMessengerClient::class)->sendWhatsapp('wa1', '+79001112233', 't', 'test:99');

        Http::assertSent(fn (Request $r) => $r->url() === 'https://parser.test/api/v1/whatsapp/profiles/wa1/messages');
    }

    public function test_messenger_offer_sender_stores_whatsapp_sent_id_and_chat_id(): void
    {
        $this->setOutreachGateLive();
        Http::fake([
            'https://parser.test/api/v1/whatsapp/profiles' => Http::response(['profiles' => [['id' => 'wa1', 'status' => 'authorized', 'connected' => true]]]),
            'https://parser.test/api/v1/whatsapp/profiles/wa1/messages' => Http::response([
                'jid' => '79001112233@s.whatsapp.net',
                'messageIds' => ['msg-wa-42'],
                'trackRepliesUntil' => now()->addWeek()->toIso8601String(),
            ], 201),
        ]);

        $recipient = $this->queuedRecipient('+79001112233');
        app(MessengerOfferSender::class)->send($recipient, null);

        $this->assertDatabaseHas('outreach_messages', [
            'campaign_recipient_id' => $recipient->id,
            'channel' => 'whatsapp',
            'direction' => 'out',
            'sent_id' => 'msg-wa-42',
            'chat_id' => '79001112233@s.whatsapp.net',
            'recipient' => '+79001112233',
        ]);
    }

    public function test_delivered_then_read_advances_funnel_without_downgrade(): void
    {
        $recipient = $this->sentRecipient();
        $out = OutreachMessage::query()->create([
            'campaign_recipient_id' => $recipient->id,
            'offer_id' => $recipient->offer_id,
            'clinic_id' => $recipient->clinic_id,
            'channel' => 'whatsapp',
            'direction' => 'out',
            'sent_id' => 'wa-sent-1',
            'status' => 'sent',
        ]);
        $handler = app(MessengerEventHandler::class);

        $handler->handle($this->parserEvent('wa-d1', 'whatsapp.message.delivered', [
            'messageId' => 'wa-sent-1',
            'clientRef' => 'cr:'.$recipient->id,
            'jid' => 'x@s.whatsapp.net',
        ]));
        $out->refresh();
        $recipient->refresh();
        $this->assertSame('delivered', $out->status);
        $this->assertNotNull($out->delivered_at);
        $this->assertSame('delivered', $recipient->status);

        $handler->handle($this->parserEvent('wa-r1', 'whatsapp.message.read', [
            'messageId' => 'wa-sent-1',
            'clientRef' => 'cr:'.$recipient->id,
        ]));
        $out->refresh();
        $recipient->refresh();
        $this->assertSame('read', $out->status);
        $this->assertSame('opened', $recipient->status);

        $handler->handle($this->parserEvent('wa-d2', 'whatsapp.message.delivered', [
            'messageId' => 'wa-sent-1',
            'clientRef' => 'cr:'.$recipient->id,
        ]));
        $out->refresh();
        $this->assertSame('read', $out->status);
    }

    public function test_whatsapp_reply_by_message_id_and_stop_opt_out(): void
    {
        $recipient = $this->sentRecipient();
        OutreachMessage::query()->create([
            'campaign_recipient_id' => $recipient->id,
            'offer_id' => $recipient->offer_id,
            'clinic_id' => $recipient->clinic_id,
            'channel' => 'whatsapp',
            'direction' => 'out',
            'sent_id' => 'wa-out-9',
            'chat_id' => '79001112233@s.whatsapp.net',
            'status' => 'sent',
        ]);

        app(MessengerEventHandler::class)->handle($this->parserEvent('wa-rep', 'whatsapp.message.reply', [
            'message' => ['id' => 'in-1', 'chatJid' => '79001112233@s.whatsapp.net', 'text' => 'СТОП', 'outgoing' => false, 'phone' => '+79001112233'],
            'inReplyTo' => ['messageId' => 'wa-out-9', 'clientRef' => 'cr:'.$recipient->id],
        ]));

        $recipient->refresh();
        $this->assertNotNull($recipient->chat_replied_at);
        $this->assertSame('unsubscribed', $recipient->status);
        $this->assertTrue(StopListEntry::blocks('whatsapp', $recipient->contact));
        $this->assertDatabaseHas('outreach_messages', ['channel' => 'whatsapp', 'direction' => 'in', 'text' => 'СТОП']);
    }

    public function test_sync_webhook_events_puts_events_without_rotating_secret(): void
    {
        Http::fake(function (Request $request) {
            if (str_ends_with($request->url(), '/api/v1/webhook') && $request->method() === 'GET') {
                return Http::response(['webhook' => ['url' => 'https://mirklinik.test/webhooks/parser', 'enabled' => true]]);
            }
            if (str_ends_with($request->url(), '/api/v1/webhook') && $request->method() === 'PUT') {
                return Http::response(['webhook' => ['events' => ParserMessengerClient::WEBHOOK_EVENTS]]);
            }

            return Http::response([], 404);
        });

        Artisan::call('parser:sync-webhook-events');

        Http::assertSent(function (Request $r): bool {
            if ($r->method() !== 'PUT' || ! str_ends_with($r->url(), '/api/v1/webhook')) {
                return false;
            }
            $events = $r['events'] ?? [];

            return ($r['rotateSecret'] ?? null) === null
                && is_array($events)
                && in_array('whatsapp.message.delivered', $events, true);
        });
    }

    /** @param  array<string, mixed>  $data */
    private function parserEvent(string $id, string $type, array $data): ParserEvent
    {
        return ParserEvent::query()->create([
            'event_id' => $id,
            'type' => $type,
            'source' => 'webhook',
            'payload' => ['type' => $type, 'data' => $data],
        ]);
    }

    private function queuedRecipient(string $contact): CampaignRecipient
    {
        $offer = $this->offer($contact);
        $campaign = Campaign::query()->create([
            'offer_template_id' => $offer->templateVersion->offer_template_id,
            'name' => 'direct',
            'channels' => ['whatsapp'],
            'status' => 'direct',
            'created_by' => User::factory()->create()->id,
            'started_at' => now(),
        ]);

        return CampaignRecipient::query()->create([
            'campaign_id' => $campaign->id,
            'offer_id' => $offer->id,
            'clinic_id' => $offer->clinic_id,
            'channel' => 'whatsapp',
            'contact' => $contact,
            'status' => 'queued',
        ]);
    }

    private function sentRecipient(): CampaignRecipient
    {
        $recipient = $this->queuedRecipient('+79001112233');
        $recipient->update(['status' => 'sent', 'sent_at' => now()]);

        return $recipient->fresh();
    }

    private function offer(string $phone): Offer
    {
        $parsed = ParsedOrganization::factory()->create(['city_id' => (int) City::query()->where('name', 'Краснодар')->value('id')]);
        $clinic = app(ParsedOrganizationImporter::class)->import($parsed, null, false);
        OrganizationContact::query()->create([
            'parsed_organization_id' => $parsed->id,
            'clinic_id' => $clinic->id,
            'type' => 'whatsapp',
            'value' => $phone,
        ]);

        return app(OfferService::class)->createFor($clinic, OfferTemplate::factory()->create());
    }
}
