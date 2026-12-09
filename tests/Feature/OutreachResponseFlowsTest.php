<?php

namespace Tests\Feature;

use App\Jobs\SendReplyVideoJob;
use App\Models\Appointment;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\City;
use App\Models\Clinic;
use App\Models\DeletionRequest;
use App\Models\Offer;
use App\Models\OfferTemplate;
use App\Models\OrganizationContact;
use App\Models\OutreachMessage;
use App\Models\ParsedOrganization;
use App\Models\ParserEvent;
use App\Models\User;
use App\Services\Offers\CampaignService;
use App\Services\Offers\MessengerEventHandler;
use App\Services\Offers\MessengerOfferSender;
use App\Services\Offers\OfferService;
use App\Services\Offers\OptOutService;
use App\Services\Offers\OutreachChainRunner;
use App\Services\Offers\ReplyVideoSender;
use App\Services\Parser\ParsedOrganizationImporter;
use App\Support\OutreachStatus;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\SetsOutreachGateLive;
use Tests\TestCase;

class OutreachResponseFlowsTest extends TestCase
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

    public function test_telegram_reply_updates_recipient_clinic_status_and_stops_chain_on_run_once(): void
    {
        ['clinic' => $clinic, 'campaign' => $campaign, 'telegram' => $tg, 'whatsapp' => $wa] = $this->chainWithTelegramSent();

        app(MessengerEventHandler::class)->handle($this->parserEvent('tg-rep-1', 'message.reply', [
            'message' => ['id' => 'in-tg-1', 'text' => 'Здравствуйте, интересно', 'outgoing' => false],
            'inReplyTo' => ['clientRef' => 'cr:'.$tg->id],
        ]));

        $tg->refresh();
        $clinic->refresh();
        $this->assertNotNull($tg->chat_replied_at);
        $this->assertDatabaseHas('outreach_messages', [
            'campaign_recipient_id' => $tg->id,
            'direction' => 'in',
            'text' => 'Здравствуйте, интересно',
        ]);
        $this->assertSame(OutreachStatus::REPLIED, $clinic->outreach_status);

        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['accounts' => [['service' => 'telegram', 'status' => 'authorized']]]),
            'https://parser.test/api/v1/whatsapp/profiles' => Http::response(['profiles' => [['id' => 'wa1', 'status' => 'authorized', 'connected' => true]]]),
        ]);
        app(OutreachChainRunner::class)->runOnce();

        $wa->refresh();
        $this->assertSame('skipped', $wa->status);
        $this->assertStringContainsString('Цепочка остановлена', (string) $wa->error);
    }

    public function test_reply_schedules_one_video_and_sends_it_with_the_offer_link(): void
    {
        config(['outreach.reply_video.enabled' => true]);
        Queue::fake();
        ['clinic' => $clinic, 'telegram' => $tg] = $this->chainWithTelegramSent();

        app(MessengerEventHandler::class)->handle($this->parserEvent('tg-video-1', 'message.reply', [
            'message' => ['id' => 'in-tg-v1', 'text' => 'Расскажите подробнее', 'outgoing' => false],
            'inReplyTo' => ['clientRef' => 'cr:'.$tg->id],
        ]));

        Queue::assertPushed(SendReplyVideoJob::class, fn (SendReplyVideoJob $job) => $job->clinicId === $clinic->id
            && $job->channel === 'telegram'
            && $job->to === $tg->contact
            && $job->isTest === false);

        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['accounts' => [['service' => 'telegram', 'status' => 'authorized']]]),
            'https://parser.test/api/v1/telegram/messages' => Http::response(['sentId' => 'tg-video-out', 'messageIds' => [77], 'chat' => ['id' => '555']]),
        ]);
        app(ReplyVideoSender::class)->send($clinic->id, $tg->offer_id, 'telegram', (string) $tg->contact, $tg->id, false);

        $video = OutreachMessage::query()->where('kind', ReplyVideoSender::KIND)->sole();
        $this->assertSame($clinic->id, $video->clinic_id);
        $offer = Offer::query()->findOrFail($tg->offer_id);
        $this->assertStringContainsString($offer->shortUrl(), (string) $video->text);
        $this->assertStringContainsString(route('offer.stop', ['code' => $offer->short_code]), (string) $video->text);
        $this->assertStringContainsString('«'.$clinic->name.'»', (string) $video->text);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/api/v1/telegram/messages')
            && ($request['media'][0]['type'] ?? null) === 'video'
            && str_ends_with((string) ($request['media'][0]['url'] ?? ''), '/media/offer/short-vertical.mp4'));

        // Второй ответ ролик уже не повторяет.
        app(MessengerEventHandler::class)->handle($this->parserEvent('tg-video-2', 'message.reply', [
            'message' => ['id' => 'in-tg-v2', 'text' => 'Спасибо', 'outgoing' => false],
            'inReplyTo' => ['clientRef' => 'cr:'.$tg->id],
        ]));
        Queue::assertPushed(SendReplyVideoJob::class, 1);
    }

    public function test_test_video_is_counted_per_recipient_and_channel(): void
    {
        config(['outreach.reply_video.enabled' => true]);
        ['clinic' => $clinic, 'telegram' => $tg] = $this->chainWithTelegramSent();
        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['accounts' => [['service' => 'telegram', 'status' => 'authorized']]]),
            'https://parser.test/api/v1/telegram/messages' => Http::response(['sentId' => 'tg-video-out', 'messageIds' => [77], 'chat' => ['id' => '555']]),
        ]);
        $this->allowOutreachTestRecipients('+79001110001', '+79001110002');
        $sender = app(ReplyVideoSender::class);

        // Между отправками сбрасываем лимит частоты: проверяем только учёт повторов.
        $sender->send($clinic->id, $tg->offer_id, 'telegram', '+79001110001', null, true);
        Cache::flush();
        $sender->send($clinic->id, $tg->offer_id, 'telegram', '+79001110002', null, true);
        Cache::flush();
        $sender->send($clinic->id, $tg->offer_id, 'telegram', '+79001110002', null, true);

        $this->assertSame(2, OutreachMessage::query()->where('kind', ReplyVideoSender::KIND)->where('is_test', true)->count());
        $this->assertTrue($sender->alreadySent($clinic->id, true, 'telegram', '+79001110001'));
        $this->assertFalse($sender->alreadySent($clinic->id, true, 'whatsapp', '+79001110001'));
    }

    public function test_first_messenger_message_goes_without_links_when_link_follows_the_reply(): void
    {
        config(['outreach.reply_video.enabled' => true]);
        ['telegram' => $tg] = $this->chainWithTelegramSent();
        $offer = Offer::query()->findOrFail($tg->offer_id);
        $offer->update(['snapshot' => [...(array) $offer->snapshot, 'telegram' => 'Здравствуйте!

Прислать ссылку на страницу клиники?']]);
        $sender = app(MessengerOfferSender::class);

        $text = $sender->composeText($offer->fresh(), null, 'telegram');
        $this->assertSame('Здравствуйте!

Прислать ссылку на страницу клиники?', $text);
        $this->assertStringNotContainsString('http', $text);

        // Без ролика после ответа ссылку некому прислать — она остаётся в первом сообщении.
        config(['outreach.reply_video.enabled' => false]);
        $this->assertStringContainsString($offer->shortUrl(), $sender->composeText($offer->fresh(), null, 'telegram'));
    }

    public function test_plain_no_counts_as_refusal_and_cancels_the_video(): void
    {
        config(['outreach.reply_video.enabled' => true]);
        Queue::fake();
        ['telegram' => $tg] = $this->chainWithTelegramSent();

        app(MessengerEventHandler::class)->handle($this->parserEvent('tg-no-1', 'message.reply', [
            'message' => ['id' => 'in-tg-no', 'text' => 'Нет, спасибо', 'outgoing' => false],
            'inReplyTo' => ['clientRef' => 'cr:'.$tg->id],
        ]));

        Queue::assertNotPushed(SendReplyVideoJob::class);
        $this->assertDatabaseHas('stop_list_entries', ['channel' => 'telegram', 'reason' => 'unsubscribed']);
    }

    public function test_night_reply_waits_for_the_morning_and_stop_cancels_the_video(): void
    {
        config(['outreach.reply_video.enabled' => true]);
        Queue::fake();
        Http::fake();
        ['clinic' => $clinic, 'telegram' => $tg] = $this->chainWithTelegramSent();

        Carbon::setTestNow(Carbon::parse('2026-10-26 23:30', 'Europe/Moscow'));
        app(ReplyVideoSender::class)->send($clinic->id, $tg->offer_id, 'telegram', (string) $tg->contact, $tg->id, false);

        $this->assertFalse(OutreachMessage::query()->where('kind', ReplyVideoSender::KIND)->exists());
        Queue::assertPushed(SendReplyVideoJob::class, fn (SendReplyVideoJob $job) => $job->clinicId === $clinic->id
            && $job->delay instanceof \DateTimeInterface
            && Carbon::instance($job->delay)->setTimezone('Europe/Moscow')->hour === 9);

        Carbon::setTestNow(Carbon::parse('2026-10-27 09:10', 'Europe/Moscow'));
        app(MessengerEventHandler::class)->handle($this->parserEvent('tg-video-stop', 'message.reply', [
            'message' => ['id' => 'in-tg-stop', 'text' => 'СТОП', 'outgoing' => false],
            'inReplyTo' => ['clientRef' => 'cr:'.$tg->id],
        ]));
        Queue::assertPushed(SendReplyVideoJob::class, 1);

        // Утренний запуск после отказа ролик не отправляет.
        app(ReplyVideoSender::class)->send($clinic->id, $tg->offer_id, 'telegram', (string) $tg->contact, $tg->id, false);
        $this->assertFalse(OutreachMessage::query()->where('kind', ReplyVideoSender::KIND)->exists());
        Http::assertNothingSent();
    }

    public function test_whatsapp_reply_by_message_id_sets_clinic_replied_status(): void
    {
        ['clinic' => $clinic, 'whatsapp' => $wa] = $this->chainWithWhatsappSent();

        OutreachMessage::query()->create([
            'campaign_recipient_id' => $wa->id,
            'offer_id' => $wa->offer_id,
            'clinic_id' => $wa->clinic_id,
            'channel' => 'whatsapp',
            'direction' => 'out',
            'sent_id' => 'wa-out-reply-1',
            'chat_id' => '79001111111@s.whatsapp.net',
            'status' => 'sent',
        ]);

        app(MessengerEventHandler::class)->handle($this->parserEvent('wa-rep-2', 'whatsapp.message.reply', [
            'message' => ['id' => 'in-wa-1', 'chatJid' => '79001111111@s.whatsapp.net', 'text' => 'Да, спасибо', 'outgoing' => false],
            'inReplyTo' => ['messageId' => 'wa-out-reply-1', 'clientRef' => 'cr:'.$wa->id],
        ]));

        $wa->refresh();
        $clinic->refresh();
        $this->assertNotNull($wa->chat_replied_at);
        $this->assertSame(OutreachStatus::REPLIED, $clinic->outreach_status);
    }

    public function test_chat_stop_opt_out_skips_remaining_steps_and_sets_refused(): void
    {
        ['clinic' => $clinic, 'telegram' => $tg, 'whatsapp' => $wa] = $this->chainWithTelegramSent();

        OutreachMessage::query()->create([
            'campaign_recipient_id' => $tg->id,
            'offer_id' => $tg->offer_id,
            'clinic_id' => $tg->clinic_id,
            'channel' => 'telegram',
            'direction' => 'out',
            'text' => 'out',
            'status' => 'sent',
        ]);

        app(MessengerEventHandler::class)->handle($this->parserEvent('tg-stop', 'message.reply', [
            'message' => ['id' => 'in-stop', 'text' => 'СТОП', 'outgoing' => false],
            'inReplyTo' => ['clientRef' => 'cr:'.$tg->id],
        ]));

        $clinic->refresh();
        $tg->refresh();
        $wa->refresh();
        $this->assertNotNull($clinic->outreach_opt_out_at);
        $this->assertSame('unsubscribed', $tg->status);
        $this->assertSame('skipped', $wa->status);
        $this->assertSame(OutreachStatus::REFUSED, $clinic->outreach_status);
    }

    public function test_chat_delete_request_sets_refused_and_pending_deletion(): void
    {
        ['clinic' => $clinic, 'telegram' => $tg] = $this->chainWithTelegramSent();

        OutreachMessage::query()->create([
            'campaign_recipient_id' => $tg->id,
            'offer_id' => $tg->offer_id,
            'clinic_id' => $tg->clinic_id,
            'channel' => 'telegram',
            'direction' => 'out',
            'text' => 'out',
            'status' => 'sent',
        ]);

        app(MessengerEventHandler::class)->handle($this->parserEvent('tg-del', 'message.reply', [
            'message' => ['id' => 'in-del', 'text' => 'удалите нас', 'outgoing' => false],
            'inReplyTo' => ['clientRef' => 'cr:'.$tg->id],
        ]));

        $clinic->refresh();
        $this->assertSame(OutreachStatus::REFUSED, $clinic->outreach_status);
        $this->assertDatabaseHas('deletion_requests', ['clinic_id' => $clinic->id, 'status' => 'pending']);
    }

    public function test_offer_page_view_marks_interested_and_stops_chain_on_run_once(): void
    {
        ['clinic' => $clinic, 'telegram' => $tg, 'whatsapp' => $wa] = $this->chainWithTelegramSent();
        $offer = Offer::query()->findOrFail($tg->offer_id);

        $this->get(route('offer.show', ['token' => $offer->token()]))->assertOk();

        $tg->refresh();
        $clinic->refresh();
        $this->assertNotNull($tg->clicked_at);
        $this->assertSame(OutreachStatus::INTERESTED, $clinic->outreach_status);

        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['accounts' => [['service' => 'telegram', 'status' => 'authorized']]]),
        ]);
        app(OutreachChainRunner::class)->runOnce();

        $wa->refresh();
        $this->assertSame('skipped', $wa->status);
        $this->assertStringContainsString('Цепочка остановлена', (string) $wa->error);
    }

    public function test_public_stop_link_refuses_and_blocks_further_sends(): void
    {
        ['clinic' => $clinic, 'whatsapp' => $wa] = $this->chainWithTelegramSent();
        $offer = Offer::query()->findOrFail($wa->offer_id);

        $this->post(route('offer.stop.submit', ['code' => $offer->short_code]), ['action' => 'stop'])
            ->assertRedirect();

        $clinic->refresh();
        $wa->refresh();
        $this->assertSame(OutreachStatus::REFUSED, $clinic->outreach_status);
        $this->assertSame('skipped', $wa->status);

        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['accounts' => [['service' => 'telegram', 'status' => 'authorized']]]),
            'https://parser.test/api/v1/whatsapp/profiles' => Http::response(['profiles' => [['id' => 'wa1', 'status' => 'authorized', 'connected' => true]]]),
            'https://parser.test/api/v1/whatsapp/profiles/wa1/messages' => Http::response(['messageIds' => ['x']], 201),
        ]);
        $result = app(OutreachChainRunner::class)->runOnce();
        $this->assertSame(0, $result['sent']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/messages'));
    }

    public function test_public_delete_then_execute_deletion_with_history_yields_data_deleted_status(): void
    {
        ['clinic' => $clinic] = $this->chainWithTelegramSent();
        $offer = Offer::query()->where('clinic_id', $clinic->id)->firstOrFail();

        $this->post(route('offer.delete.submit', ['code' => $offer->short_code]), [
            'action' => 'delete',
            'confirm' => '1',
        ])->assertRedirect();

        $clinic->refresh();
        $this->assertSame(OutreachStatus::REFUSED, $clinic->outreach_status);

        Appointment::query()->create([
            'clinic_id' => $clinic->id,
            'patient_name' => 'Пациент',
            'patient_phone' => '+79001234567',
            'status' => 'new',
            'source' => 'online',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHour(),
        ]);

        $request = DeletionRequest::query()->where('clinic_id', $clinic->id)->where('status', 'pending')->firstOrFail();
        app(OptOutService::class)->executeDeletion($request, $this->superadmin());

        $clinic->refresh();
        $request->refresh();
        $this->assertSame('kept', $request->status);
        $this->assertSame(OutreachStatus::DATA_DELETED, $clinic->outreach_status);
    }

    public function test_mark_connected_sets_clinic_connected_status(): void
    {
        ['clinic' => $clinic, 'telegram' => $tg] = $this->chainWithTelegramSent();
        $offer = Offer::query()->findOrFail($tg->offer_id);

        app(OfferService::class)->markConnected($offer, null);

        $tg->refresh();
        $clinic->refresh();
        $this->assertNotNull($tg->connected_at);
        $this->assertSame('connected', $tg->status);
        $this->assertSame(OutreachStatus::CONNECTED, $clinic->outreach_status);
    }

    /** @return array{clinic: Clinic, campaign: Campaign, telegram: CampaignRecipient, whatsapp: CampaignRecipient} */
    private function chainWithTelegramSent(): array
    {
        $clinic = $this->chainClinic();
        $this->phoneContact($clinic, '+79001111111', ['telegram' => true, 'whatsapp' => true]);
        $campaign = $this->chainCampaign([$clinic->id]);
        app(CampaignService::class)->build($campaign, null);
        $campaign->update(['status' => 'running', 'started_at' => now()]);

        $telegram = $campaign->recipients()->where('channel', 'telegram')->firstOrFail();
        $telegram->update(['status' => 'sent', 'sent_at' => now()]);
        OutreachMessage::query()->create([
            'campaign_recipient_id' => $telegram->id,
            'offer_id' => $telegram->offer_id,
            'clinic_id' => $telegram->clinic_id,
            'channel' => 'telegram',
            'direction' => 'out',
            'sent_id' => 'tg-sent-chain',
            'text' => 'КП',
            'status' => 'sent',
        ]);

        $whatsapp = $campaign->recipients()->where('channel', 'whatsapp')->firstOrFail();
        $this->assertContains($whatsapp->status, ['waiting', 'queued']);

        return [
            'clinic' => $clinic->fresh(),
            'campaign' => $campaign->fresh(),
            'telegram' => $telegram->fresh(),
            'whatsapp' => $whatsapp->fresh(),
        ];
    }

    /** @return array{clinic: Clinic, campaign: Campaign, whatsapp: CampaignRecipient} */
    private function chainWithWhatsappSent(): array
    {
        $ctx = $this->chainWithTelegramSent();
        $whatsapp = $ctx['whatsapp'];
        $whatsapp->update(['status' => 'sent', 'sent_at' => now(), 'chain_position' => $whatsapp->chain_position]);

        return [
            'clinic' => $ctx['clinic'],
            'campaign' => $ctx['campaign'],
            'whatsapp' => $whatsapp->fresh(),
        ];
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

    /** @param  list<int>  $clinicIds */
    private function chainCampaign(array $clinicIds): Campaign
    {
        return Campaign::query()->create([
            'name' => 'response-flows',
            'offer_template_id' => OfferTemplate::factory()->create()->id,
            'channels' => ['email', 'telegram'],
            'filters' => ['ids' => $clinicIds],
            'strategy' => 'chain',
            'status' => 'draft',
            'created_by' => User::factory()->create()->id,
        ]);
    }

    private function chainClinic(): Clinic
    {
        $parsed = ParsedOrganization::factory()->create(['city_id' => (int) City::query()->where('name', 'Краснодар')->value('id')]);

        return app(ParsedOrganizationImporter::class)->import($parsed, null, false);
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

    private function superadmin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['role' => 'superadmin', 'status' => 'active'])->save();

        return $admin;
    }
}
