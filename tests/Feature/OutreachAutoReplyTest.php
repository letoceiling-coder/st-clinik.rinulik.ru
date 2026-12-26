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
use App\Models\OutreachReplyDraft;
use App\Models\ParsedOrganization;
use App\Models\ParserEvent;
use App\Models\User;
use App\Services\Offers\CampaignService;
use App\Services\Offers\MessengerEventHandler;
use App\Services\Offers\ReplyAssistantSettings;
use App\Services\Offers\ReplyDraftService;
use App\Services\Parser\ParsedOrganizationImporter;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\SetsOutreachGateLive;
use Tests\TestCase;

class OutreachAutoReplyTest extends TestCase
{
    use RefreshDatabase;
    use SetsOutreachGateLive;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
        config([
            'services.parser_ai.base_url' => 'https://parser.test',
            'services.parser_ai.api_key' => 'pai_test',
            'services.openrouter.api_key' => 'or_test',
            'services.openrouter.base_url' => 'https://openrouter.test/api/v1',
            'outreach.reply_video.enabled' => false,
            'outreach.rate_limits.send.telegram' => ['min_interval' => 0, 'daily' => 40],
        ]);
        Cache::flush();
        $this->setOutreachGateLive();
        Carbon::setTestNow(Carbon::parse('2026-10-26 12:00', 'Europe/Moscow'));
        app(ReplyAssistantSettings::class)->save(true, 'Базовый тариф бесплатный.', true);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_typical_question_is_answered_in_telegram(): void
    {
        $this->fakeServices('Базовый тариф бесплатный.');

        $this->inbound($this->recipient(), 'Это бесплатно?');

        $draft = OutreachReplyDraft::query()->sole();
        $this->assertSame(OutreachReplyDraft::SENT, $draft->status);
        $this->assertNull($draft->sent_by);
        $this->assertStringStartsWith('Я виртуальный помощник', (string) $this->outgoing()->sole()->text);
    }

    public function test_unknown_question_is_handed_to_operator_once(): void
    {
        $this->fakeServices('НУЖЕН_ЧЕЛОВЕК');
        $recipient = $this->recipient();

        $this->inbound($recipient, 'А интеграция с 1С есть?');
        $this->inbound($recipient, 'И с МИС есть?');

        $this->assertStringStartsWith(ReplyDraftService::handoffText(), (string) $this->outgoing()->sole()->text);
        $this->assertTrue(OutreachReplyDraft::query()->where('status', OutreachReplyDraft::PENDING)->sole()->needs_human);
    }

    public function test_operator_topic_never_reaches_the_model(): void
    {
        $this->fakeServices('Дадим скидку.');

        $this->inbound($this->recipient(), 'Можно скидку?');

        $this->assertStringStartsWith(ReplyDraftService::handoffText(), (string) $this->outgoing()->sole()->text);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'openrouter.test'));
    }

    public function test_assistant_is_silent_after_operator_takes_the_dialog(): void
    {
        $this->fakeServices('Базовый тариф бесплатный.');
        $recipient = $this->recipient();
        app(ReplyDraftService::class)->takeOver($recipient->id);

        $this->inbound($recipient->refresh(), 'Это бесплатно?');

        $this->assertSame(0, $this->outgoing()->count());
        $this->assertSame(OutreachReplyDraft::PENDING, OutreachReplyDraft::query()->sole()->status);
    }

    public function test_answered_question_does_not_also_send_the_video(): void
    {
        config(['outreach.reply_video.enabled' => true]);
        Queue::fake();

        $this->inbound($this->recipient(), 'Это бесплатно?');

        Queue::assertNotPushed(SendReplyVideoJob::class);
    }

    public function test_request_for_a_link_gets_the_video_not_an_operator(): void
    {
        config(['outreach.reply_video.enabled' => true]);
        Queue::fake();

        $this->inbound($this->recipient(), 'Пришлите ссылку, пожалуйста?');

        Queue::assertPushed(SendReplyVideoJob::class);
    }

    public function test_handoff_alerts_the_operator(): void
    {
        $this->fakeServices('НУЖЕН_ЧЕЛОВЕК');
        $admin = User::factory()->create(['role' => 'superadmin', 'status' => 'active']);

        $this->inbound($this->recipient(), 'А интеграция с 1С есть?');

        $this->assertDatabaseHas('user_notifications', ['user_id' => $admin->id, 'type' => 'offer_dialog_operator', 'url' => route('crm.dialogs')]);
    }

    public function test_clinic_autoresponder_is_ignored(): void
    {
        $this->fakeServices('Здравствуйте!');
        $recipient = $this->recipient();

        $this->inbound($recipient, 'Спасибо за обращение в клинику! Чем мы можем вам помочь?');

        $this->assertNull($recipient->refresh()->chat_replied_at);
        $this->assertSame(0, OutreachReplyDraft::query()->count());
        $this->assertSame(0, $this->outgoing()->count());
    }

    public function test_same_message_from_two_events_is_stored_once(): void
    {
        $this->fakeServices('Здравствуйте!');
        $recipient = $this->recipient();

        foreach (['telegram.message.received', 'telegram.message.reply'] as $type) {
            app(MessengerEventHandler::class)->handle(ParserEvent::query()->create([
                'event_id' => 'dup-'.$type,
                'type' => $type,
                'source' => 'webhook',
                'payload' => ['type' => $type, 'data' => [
                    'chat' => ['id' => '555'],
                    'message' => ['id' => '42', 'text' => 'Присылайте', 'outgoing' => false],
                    'inReplyTo' => ['clientRef' => 'cr:'.$recipient->id],
                ]],
            ]));
        }

        $this->assertSame(1, OutreachMessage::query()->where('direction', 'in')->count());
        $this->assertSame(1, (int) $recipient->refresh()->chat_reply_count);
    }

    private function outgoing()
    {
        return OutreachMessage::query()->where('direction', 'out');
    }

    private function fakeServices(string $answer): void
    {
        Http::fake([
            'https://openrouter.test/*' => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => $answer]]]]),
            'https://parser.test/api/v1/connections' => Http::response(['accounts' => [['service' => 'telegram', 'status' => 'authorized']]]),
            'https://parser.test/api/v1/telegram/messages' => Http::response(['messageIds' => ['m1']]),
        ]);
    }

    private function inbound(CampaignRecipient $recipient, string $text): void
    {
        $type = 'telegram.message.reply';
        app(MessengerEventHandler::class)->handle(ParserEvent::query()->create([
            'event_id' => 'auto-'.md5($text),
            'type' => $type,
            'source' => 'webhook',
            'payload' => ['type' => $type, 'data' => [
                'message' => ['id' => 'in-'.md5($text), 'text' => $text, 'outgoing' => false],
                'inReplyTo' => ['clientRef' => 'cr:'.$recipient->id],
            ]],
        ]));
    }

    private function recipient(): CampaignRecipient
    {
        $parsed = ParsedOrganization::factory()->create(['city_id' => (int) City::query()->where('name', 'Краснодар')->value('id')]);
        /** @var Clinic $clinic */
        $clinic = app(ParsedOrganizationImporter::class)->import($parsed, null, false);
        OrganizationContact::query()->create([
            'clinic_id' => $clinic->id,
            'type' => 'phone',
            'value' => '+79001111111',
            'presence' => ['telegram' => ['exists' => true, 'checked_at' => now()->toIso8601String()]],
        ]);
        $campaign = Campaign::query()->create([
            'name' => 'auto',
            'offer_template_id' => OfferTemplate::factory()->create()->id,
            'channels' => ['telegram'],
            'filters' => ['ids' => [$clinic->id]],
            'strategy' => 'chain',
            'status' => 'draft',
            'created_by' => User::factory()->create()->id,
        ]);
        app(CampaignService::class)->build($campaign, null);

        return $campaign->recipients()->where('channel', 'telegram')->firstOrFail();
    }
}
