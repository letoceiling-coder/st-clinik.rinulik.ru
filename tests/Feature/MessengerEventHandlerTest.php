<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\City;
use App\Models\OfferTemplate;
use App\Models\OutreachMessage;
use App\Models\ParsedOrganization;
use App\Models\ParserEvent;
use App\Models\StopListEntry;
use App\Models\User;
use App\Services\Offers\MessengerEventHandler;
use App\Services\Offers\OfferService;
use App\Services\Parser\ParsedOrganizationImporter;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MessengerEventHandlerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
    }

    public function test_reply_stores_inbound_without_funnel_replied_status(): void
    {
        $recipient = $this->recipient();
        OutreachMessage::query()->create([
            'campaign_recipient_id' => $recipient->id,
            'offer_id' => $recipient->offer_id,
            'clinic_id' => $recipient->clinic_id,
            'channel' => 'telegram',
            'direction' => 'out',
            'sent_id' => 'sent-1',
            'chat_id' => '42',
            'status' => 'sent',
        ]);
        $event = ParserEvent::query()->create([
            'event_id' => 'e1',
            'type' => 'message.reply',
            'source' => 'webhook',
            'payload' => [
                'type' => 'message.reply',
                'data' => [
                    'chat' => ['id' => '42'],
                    'message' => ['id' => '99', 'text' => 'Интересно', 'outgoing' => false],
                    'inReplyTo' => ['clientRef' => 'cr:'.$recipient->id, 'sentId' => 'sent-1'],
                ],
            ],
        ]);

        app(MessengerEventHandler::class)->handle($event);

        $recipient->refresh();
        $this->assertNotNull($recipient->chat_replied_at);
        $this->assertSame(1, $recipient->chat_reply_count);
        $this->assertNotSame('replied', $recipient->status);
        $this->assertDatabaseHas('outreach_messages', ['campaign_recipient_id' => $recipient->id, 'direction' => 'in', 'text' => 'Интересно']);
    }

    public function test_stop_reply_unsubscribes(): void
    {
        $recipient = $this->recipient();
        $event = ParserEvent::query()->create([
            'event_id' => 'e2',
            'type' => 'message.reply',
            'source' => 'webhook',
            'payload' => [
                'type' => 'message.reply',
                'data' => [
                    'chat' => ['id' => '7'],
                    'message' => ['id' => '1', 'text' => 'СТОП', 'outgoing' => false],
                    'inReplyTo' => ['clientRef' => 'cr:'.$recipient->id],
                ],
            ],
        ]);

        app(MessengerEventHandler::class)->handle($event);
        $recipient->refresh();

        $this->assertSame('unsubscribed', $recipient->status);
        $this->assertTrue(StopListEntry::blocks('telegram', $recipient->contact));
    }

    public function test_read_marks_opened(): void
    {
        $recipient = $this->recipient(['status' => 'sent']);
        OutreachMessage::query()->create([
            'campaign_recipient_id' => $recipient->id,
            'offer_id' => $recipient->offer_id,
            'clinic_id' => $recipient->clinic_id,
            'channel' => 'telegram',
            'direction' => 'out',
            'sent_id' => 'sent-read',
            'status' => 'sent',
        ]);
        $event = ParserEvent::query()->create([
            'event_id' => 'e3',
            'type' => 'message.read',
            'source' => 'webhook',
            'payload' => [
                'type' => 'message.read',
                'data' => ['sent' => ['sentId' => 'sent-read', 'clientRef' => 'cr:'.$recipient->id]],
            ],
        ]);

        app(MessengerEventHandler::class)->handle($event);
        $recipient->refresh();

        $this->assertSame('opened', $recipient->status);
        $this->assertNotNull($recipient->chat_read_at);
        $this->assertDatabaseHas('outreach_messages', ['sent_id' => 'sent-read', 'status' => 'read']);
    }

    private function recipient(array $over = []): CampaignRecipient
    {
        $parsed = ParsedOrganization::factory()->create(['city_id' => (int) City::query()->where('name', 'Краснодар')->value('id')]);
        $clinic = app(ParsedOrganizationImporter::class)->import($parsed, null, false);
        $offer = app(OfferService::class)->createFor($clinic, OfferTemplate::factory()->create());
        $campaign = Campaign::query()->create([
            'offer_template_id' => $offer->templateVersion->offer_template_id,
            'name' => 'test',
            'channels' => ['telegram'],
            'status' => 'direct',
            'created_by' => User::factory()->create()->id,
            'started_at' => now(),
        ]);

        return CampaignRecipient::query()->create(array_merge([
            'campaign_id' => $campaign->id,
            'offer_id' => $offer->id,
            'clinic_id' => $offer->clinic_id,
            'channel' => 'telegram',
            'contact' => '@clinic',
            'status' => 'sent',
            'sent_at' => now(),
        ], $over));
    }
}
