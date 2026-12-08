<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\City;
use App\Models\Offer;
use App\Models\OfferTemplate;
use App\Models\OrganizationContact;
use App\Models\ParsedOrganization;
use App\Models\User;
use App\Services\Offers\MessengerOfferSender;
use App\Services\Offers\OfferDispatchService;
use App\Services\Offers\OfferService;
use App\Services\Offers\OutreachRateGuard;
use App\Services\Parser\ParsedOrganizationImporter;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Concerns\SetsOutreachGateLive;
use Tests\TestCase;

class MessengerOfferSenderTest extends TestCase
{
    use RefreshDatabase;
    use SetsOutreachGateLive;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
        $this->setOutreachGateLive();
        $this->allowOutreachTestRecipients('@nick', '+79001112233', '+79002223344');
    }

    public function test_telegram_send_posts_to_parser_and_stores_outbound(): void
    {
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'pai_test']);
        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response([
                'accounts' => [['service' => 'telegram', 'status' => 'authorized']],
            ]),
            'https://parser.test/api/v1/telegram/messages' => Http::response([
                'sentId' => 's1',
                'chat' => ['id' => '100'],
                'messageIds' => ['55'],
                'trackRepliesUntil' => now()->addWeek()->toIso8601String(),
            ], 201),
        ]);

        $recipient = $this->queuedRecipient('telegram', '@nick');
        app(MessengerOfferSender::class)->send($recipient, User::factory()->create());

        Http::assertSent(fn (Request $r) => $r->url() === 'https://parser.test/api/v1/telegram/messages'
            && $r['trackReplies'] === true
            && $r['clientRef'] === 'cr:'.$recipient->id
            && $r['to'] === '@nick');
        $this->assertDatabaseHas('outreach_messages', ['campaign_recipient_id' => $recipient->id, 'direction' => 'out', 'sent_id' => 's1']);
    }

    public function test_429_maps_to_runtime_exception_with_retry_text(): void
    {
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'pai_test']);
        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['accounts' => [['service' => 'telegram', 'status' => 'authorized']]]),
            'https://parser.test/api/v1/telegram/messages' => Http::response(['error' => 'limit', 'code' => 'DAILY_LIMIT', 'retryAfter' => 30], 429),
        ]);
        $recipient = $this->queuedRecipient('telegram', '@nick');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('повторите через 30 с');
        app(MessengerOfferSender::class)->send($recipient, null);
    }

    public function test_second_max_send_within_interval_throws_without_http(): void
    {
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'pai_test']);
        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['max' => [['id' => 'p1', 'status' => 'authorized']]]),
            'https://parser.test/api/v1/max/profiles/p1/messages' => Http::response(['sentId' => 's1', 'chatId' => '1', 'messageIds' => ['1']], 201),
        ]);
        Cache::flush();
        $sender = app(MessengerOfferSender::class);
        $recipient = $this->queuedRecipient('max', '+79001112233');
        $sender->send($recipient, null);
        Http::fake();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('следующая отправка через');
        $sender->sendRaw('max', '+79001112233', 't', 'test:2', null);
    }

    public function test_send_interval_429_sets_block(): void
    {
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'pai_test']);
        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['max' => [['id' => 'p1', 'status' => 'authorized']]]),
            'https://parser.test/api/v1/max/profiles/p1/messages' => Http::response(['error' => 'wait', 'code' => 'SEND_INTERVAL', 'retryAfter' => 25], 429),
        ]);
        Cache::flush();
        $sender = app(MessengerOfferSender::class);
        try {
            $sender->sendRaw('max', '+79002223344', 't', 'test:3', null);
        } catch (RuntimeException) {
            // expected
        }
        $guard = app(OutreachRateGuard::class);
        $this->assertGreaterThan(0, $guard->wait('send', 'max'));
    }

    public function test_dispatch_channels_messenger_when_parser_configured(): void
    {
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'pai_test']);
        Http::fake(['https://parser.test/api/v1/connections' => Http::response(['accounts' => [['service' => 'telegram', 'status' => 'authorized']]])]);

        $offer = $this->offer(['telegram' => '@clinic']);
        $channels = collect(app(OfferDispatchService::class)->channels($offer))->keyBy('key');

        $this->assertSame('messenger', $channels['telegram']['mode']);
        config(['services.parser_ai.api_key' => null]);
        Http::fake();
        $manual = collect(app(OfferDispatchService::class)->channels($offer))->firstWhere('key', 'telegram');
        $this->assertSame('manual', $manual['mode']);
    }

    private function queuedRecipient(string $channel, string $contact): CampaignRecipient
    {
        $offer = $this->offer([$channel => $contact]);
        $campaign = Campaign::query()->create([
            'offer_template_id' => $offer->templateVersion->offer_template_id,
            'name' => 'direct',
            'channels' => [$channel],
            'status' => 'direct',
            'created_by' => User::factory()->create()->id,
            'started_at' => now(),
        ]);

        return CampaignRecipient::query()->create([
            'campaign_id' => $campaign->id,
            'offer_id' => $offer->id,
            'clinic_id' => $offer->clinic_id,
            'channel' => $channel,
            'contact' => $contact,
            'status' => 'queued',
        ]);
    }

    /** @param array<string, string> $contacts */
    private function offer(array $contacts = []): Offer
    {
        $parsed = ParsedOrganization::factory()->create(['city_id' => (int) City::query()->where('name', 'Краснодар')->value('id')]);
        $clinic = app(ParsedOrganizationImporter::class)->import($parsed, null, false);
        foreach ($contacts as $type => $value) {
            OrganizationContact::query()->create([
                'parsed_organization_id' => $parsed->id,
                'clinic_id' => $clinic->id,
                'type' => $type,
                'value' => $value,
            ]);
        }

        return app(OfferService::class)->createFor($clinic, OfferTemplate::factory()->create());
    }
}
