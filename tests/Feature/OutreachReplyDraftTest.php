<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\City;
use App\Models\Clinic;
use App\Models\OfferTemplate;
use App\Models\OrganizationContact;
use App\Models\OutreachReplyDraft;
use App\Models\ParsedOrganization;
use App\Models\ParserEvent;
use App\Models\User;
use App\Services\Offers\CampaignService;
use App\Services\Offers\MessengerEventHandler;
use App\Services\Offers\OutreachRateGuard;
use App\Services\Offers\ReplyAssistantSettings;
use App\Services\Offers\ReplyDraftService;
use App\Services\Parser\ParsedOrganizationImporter;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\SetsOutreachGateLive;
use Tests\TestCase;

class OutreachReplyDraftTest extends TestCase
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
        ]);
        Cache::flush();
        $this->setOutreachGateLive();
    }

    public function test_incoming_question_gets_draft_and_nothing_is_sent(): void
    {
        app(ReplyAssistantSettings::class)->save(true, 'Страница в каталоге бесплатна.');
        $this->fakeModel('Здравствуйте! Страница бесплатна.');
        $recipient = $this->recipient();

        $this->inbound($recipient, 'Что потом? Мой номер +7 900 222-33-44');

        $draft = OutreachReplyDraft::query()->sole();
        $this->assertSame('Здравствуйте! Страница бесплатна.', $draft->draft);
        $this->assertFalse($draft->needs_human);
        $this->assertDatabaseMissing('outreach_messages', ['direction' => 'out']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'openrouter.test')
            && ! str_contains($r->body(), '222-33-44'));
    }

    public function test_unknown_question_is_left_to_manager(): void
    {
        app(ReplyAssistantSettings::class)->save(true, 'Страница в каталоге бесплатна.');
        $this->fakeModel('НУЖЕН_ЧЕЛОВЕК');

        $this->inbound($this->recipient(), 'Сделаете нам скидку?');

        $draft = OutreachReplyDraft::query()->sole();
        $this->assertTrue($draft->needs_human);
        $this->assertNull($draft->draft);
    }

    public function test_empty_knowledge_base_never_calls_the_model(): void
    {
        Http::fake();

        $this->inbound($this->recipient(), 'Какая вам выгода?');

        $this->assertTrue(OutreachReplyDraft::query()->sole()->needs_human);
        Http::assertNothingSent();
    }

    public function test_manager_sends_the_reply_once(): void
    {
        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['accounts' => []]),
            'https://parser.test/api/v1/whatsapp/profiles' => Http::response(['profiles' => [['id' => 'wa1', 'status' => 'authorized', 'connected' => true]]]),
            'https://parser.test/api/v1/whatsapp/profiles/wa1/messages' => Http::response(['messageId' => 'm1']),
        ]);
        $this->inbound($this->recipient(), 'Какая вам выгода?');
        $draft = OutreachReplyDraft::query()->sole();
        $manager = User::factory()->create();

        $drafts = app(ReplyDraftService::class);
        $this->assertNull($drafts->send($draft, 'Зарабатываем на тарифах.', $manager));
        $this->assertNotNull($drafts->send($draft, 'Зарабатываем на тарифах.', $manager));

        $this->assertSame(OutreachReplyDraft::SENT, $draft->refresh()->status);
        $this->assertDatabaseCount('outreach_messages', 2);
        $this->assertDatabaseHas('outreach_messages', ['direction' => 'out', 'kind' => ReplyDraftService::KIND]);
    }

    public function test_refusal_closes_pending_dialog(): void
    {
        Http::fake();
        $recipient = $this->recipient();
        $this->inbound($recipient, 'Что это?');

        $this->inbound($recipient, 'Не пишите нам');

        $this->assertSame(OutreachReplyDraft::DISMISSED, OutreachReplyDraft::query()->sole()->status);
    }

    public function test_dialog_reply_does_not_wait_for_the_outreach_pause(): void
    {
        config(['outreach.rate_limits.send.whatsapp' => ['min_interval' => 240, 'max_interval' => 600, 'daily' => 15, 'reply_interval' => 0]]);
        $guard = app(OutreachRateGuard::class);
        $guard->hit('send', 'whatsapp');

        $this->assertGreaterThan(0, $guard->wait('send', 'whatsapp'));
        $this->assertSame(0, $guard->wait('send', 'whatsapp', true));
    }

    private function fakeModel(string $answer): void
    {
        Http::fake([
            'https://openrouter.test/*' => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => $answer]]]]),
        ]);
    }

    private function inbound(CampaignRecipient $recipient, string $text): void
    {
        $type = 'whatsapp.message.reply';
        app(MessengerEventHandler::class)->handle(ParserEvent::query()->create([
            'event_id' => 'draft-'.md5($text),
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
            'presence' => ['whatsapp' => ['exists' => true, 'checked_at' => now()->toIso8601String()]],
        ]);
        $campaign = Campaign::query()->create([
            'name' => 'drafts',
            'offer_template_id' => OfferTemplate::factory()->create()->id,
            'channels' => ['whatsapp'],
            'filters' => ['ids' => [$clinic->id]],
            'strategy' => 'chain',
            'status' => 'draft',
            'created_by' => User::factory()->create()->id,
        ]);
        app(CampaignService::class)->build($campaign, null);

        return $campaign->recipients()->where('channel', 'whatsapp')->firstOrFail();
    }
}
