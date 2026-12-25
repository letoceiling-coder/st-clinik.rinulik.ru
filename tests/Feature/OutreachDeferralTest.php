<?php

namespace Tests\Feature;

use App\Jobs\SendReplyVideoJob;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\City;
use App\Models\Clinic;
use App\Models\OfferTemplate;
use App\Models\OrganizationContact;
use App\Models\OutreachMessage;
use App\Models\ParsedOrganization;
use App\Models\ParserEvent;
use App\Models\User;
use App\Services\Offers\CampaignService;
use App\Services\Offers\MessengerEventHandler;
use App\Services\Offers\OutreachChainRunner;
use App\Services\Offers\OutreachRateGuard;
use App\Services\Parser\ParsedOrganizationImporter;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SetsOutreachGateLive;
use Tests\TestCase;

class OutreachDeferralTest extends TestCase
{
    use RefreshDatabase;
    use SetsOutreachGateLive;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'pai_test']);
        Cache::flush();
        $this->setOutreachGateLive();
        Carbon::setTestNow(Carbon::parse('2026-10-26 12:00', 'Europe/Moscow'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_parser_daily_limit_keeps_recipient_queued_until_tomorrow(): void
    {
        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['accounts' => []]),
            'https://parser.test/api/v1/whatsapp/profiles' => Http::response(['profiles' => [['id' => 'wa1', 'status' => 'authorized', 'connected' => true]]]),
            'https://parser.test/api/v1/whatsapp/profiles/wa1/messages' => Http::response(['error' => 'Отправлено 30 из 30 за сутки'], 429),
        ]);
        $recipient = $this->queuedWhatsapp();

        $result = app(OutreachChainRunner::class)->runOnce();

        $recipient->refresh();
        $this->assertSame(0, $result['sent']);
        $this->assertSame('queued', $recipient->status);
        $this->assertSame(0, (int) $recipient->attempts);
        $this->assertTrue($recipient->available_at->greaterThanOrEqualTo(Carbon::parse('2026-10-27 00:00', 'Europe/Moscow')->subSecond()));
        $this->assertGreaterThan(3600, app(OutreachRateGuard::class)->wait('send', 'whatsapp'));
    }

    public function test_disconnected_channel_does_not_spend_attempts(): void
    {
        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['accounts' => []]),
            'https://parser.test/api/v1/whatsapp/profiles' => Http::response(['profiles' => [['id' => 'wa1', 'status' => 'disconnected', 'connected' => false]]]),
        ]);
        $recipient = $this->queuedWhatsapp();

        app(OutreachChainRunner::class)->runOnce();

        $recipient->refresh();
        $this->assertSame('queued', $recipient->status);
        $this->assertSame(0, (int) $recipient->attempts);
        $this->assertTrue($recipient->available_at->greaterThan(now()->addMinutes(9)));
    }

    public function test_reply_reserve_is_available_only_to_replies(): void
    {
        config(['outreach.rate_limits.send.whatsapp' => ['min_interval' => 0, 'daily' => 1, 'reply_reserve' => 1]]);
        $guard = app(OutreachRateGuard::class);
        $guard->hit('send', 'whatsapp');

        $this->assertGreaterThan(0, $guard->wait('send', 'whatsapp'));
        $this->assertSame(0, $guard->wait('send', 'whatsapp', true));
    }

    public function test_reply_video_waits_for_the_limit_instead_of_failing(): void
    {
        config(['outreach.reply_video.enabled' => true]);
        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['accounts' => [['service' => 'telegram', 'status' => 'authorized']]]),
        ]);
        $recipient = $this->queuedWhatsapp();
        app(OutreachRateGuard::class)->blockFor('send', 'telegram', 1200);

        $job = (new SendReplyVideoJob($recipient->clinic_id, $recipient->offer_id, 'telegram', '+79001111111', $recipient->id, false))
            ->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        $job->assertReleased();
        $this->assertFalse(OutreachMessage::query()->where('direction', 'out')->exists());
    }

    /** @return array<string, array{string}> */
    public static function refusals(): array
    {
        return [
            'greeting first' => ['Добрый день. На данный момент не актуально, спасибо 😊'],
            'not interested' => ['Здравствуйте! Нас это не интересует.'],
            'short no' => ['Спасибо, не надо 🙏'],
            'do not write' => ['Пожалуйста, больше не пишите'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_polite_refusal_is_recognised(string $text): void
    {
        config(['outreach.reply_video.enabled' => true]);
        Queue::fake();
        $recipient = $this->queuedWhatsapp();

        $this->inbound($recipient, $text);

        Queue::assertNotPushed(SendReplyVideoJob::class);
        $this->assertSame('unsubscribed', $recipient->refresh()->status);
    }

    public function test_interested_reply_is_not_treated_as_refusal(): void
    {
        Queue::fake();
        $recipient = $this->queuedWhatsapp();

        $this->inbound($recipient, 'Здравствуйте. Да, присылайте');

        $this->assertNotSame('unsubscribed', $recipient->refresh()->status);
        $this->assertDatabaseMissing('stop_list_entries', ['channel' => 'whatsapp']);
    }

    private function inbound(CampaignRecipient $recipient, string $text): void
    {
        $type = 'whatsapp.message.reply';
        app(MessengerEventHandler::class)->handle(ParserEvent::query()->create([
            'event_id' => 'deferral-'.md5($text),
            'type' => $type,
            'source' => 'webhook',
            'payload' => ['type' => $type, 'data' => [
                'message' => ['id' => 'in-1', 'text' => $text, 'outgoing' => false],
                'inReplyTo' => ['clientRef' => 'cr:'.$recipient->id],
            ]],
        ]));
    }

    private function queuedWhatsapp(): CampaignRecipient
    {
        $parsed = ParsedOrganization::factory()->create(['city_id' => (int) City::query()->where('name', 'Краснодар')->value('id')]);
        /** @var Clinic $clinic */
        $clinic = app(ParsedOrganizationImporter::class)->import($parsed, null, false);
        OrganizationContact::query()->create([
            'clinic_id' => $clinic->id,
            'type' => 'phone',
            'value' => '+79001111111',
            'presence' => ['whatsapp' => ['exists' => true, 'checked_at' => now()->toIso8601String()]],
        ]);
        $campaign = Campaign::query()->create([
            'name' => 'deferral',
            'offer_template_id' => OfferTemplate::factory()->create()->id,
            'channels' => ['whatsapp'],
            'filters' => ['ids' => [$clinic->id]],
            'strategy' => 'chain',
            'status' => 'draft',
            'created_by' => User::factory()->create()->id,
        ]);
        app(CampaignService::class)->build($campaign, null);
        $campaign->update(['status' => 'running', 'started_at' => now()]);

        return $campaign->recipients()->where('channel', 'whatsapp')->firstOrFail();
    }
}
