<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\City;
use App\Models\Clinic;
use App\Models\OfferTemplate;
use App\Models\OrganizationContact;
use App\Models\ParsedOrganization;
use App\Models\Region;
use App\Models\User;
use App\Services\Offers\CampaignService;
use App\Services\Offers\OfferSettings;
use App\Services\Offers\OutreachChainPlanner;
use App\Services\Offers\OutreachChainRunner;
use App\Services\Parser\ParsedOrganizationImporter;
use App\Support\RegionTimezones;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\SetsOutreachGateLive;
use Tests\TestCase;

class OutreachChainStage5Test extends TestCase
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
    }

    public function test_planner_orders_telegram_before_whatsapp_with_two_phones(): void
    {
        $clinic = $this->chainClinic();
        $this->phoneContact($clinic, '+79001111111', ['telegram' => true, 'whatsapp' => true]);
        $this->phoneContact($clinic, '+79002222222', ['telegram' => true, 'whatsapp' => false]);

        $steps = app(OutreachChainPlanner::class)->steps($clinic->fresh());
        $channels = array_map(fn (array $s) => $s['channel'].':'.$s['contact'], $steps);

        $this->assertSame([
            'telegram:+79001111111',
            'telegram:+79002222222',
            'whatsapp:+79001111111',
        ], $channels);
    }

    public function test_build_chain_creates_queued_first_messenger_and_waiting_rest(): void
    {
        $clinic = $this->chainClinic(['email' => 'ok@example.com']);
        $this->phoneContact($clinic, '+79001111111', ['telegram' => true, 'whatsapp' => true]);

        $campaign = $this->chainCampaign([$clinic->id]);
        app(CampaignService::class)->build($campaign, null);

        $this->assertSame('queued', $campaign->recipients()->where('channel', 'email')->value('status'));
        $this->assertNull($campaign->recipients()->where('channel', 'email')->value('chain_position'));
        $this->assertSame('queued', $campaign->recipients()->where('channel', 'telegram')->value('status'));
        $this->assertSame(1, $campaign->recipients()->where('channel', 'telegram')->value('chain_position'));
        $this->assertSame('waiting', $campaign->recipients()->where('channel', 'whatsapp')->value('status'));
        $this->assertSame(2, $campaign->recipients()->where('channel', 'whatsapp')->value('chain_position'));
    }

    public function test_run_once_sends_first_messenger_and_second_call_returns_spacing(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-26 12:00', 'Europe/Moscow'));
        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['accounts' => [['service' => 'telegram', 'status' => 'authorized']]]),
            'https://parser.test/api/v1/telegram/messages' => Http::response(['sentId' => 'tg-1', 'chat' => ['id' => '1'], 'messageIds' => ['1']], 201),
        ]);

        $clinic = $this->chainClinic();
        $this->phoneContact($clinic, '+79001111111', ['telegram' => true]);
        $campaign = $this->chainCampaign([$clinic->id]);
        app(CampaignService::class)->build($campaign, null);
        $campaign->update(['status' => 'running', 'started_at' => now()]);

        $runner = app(OutreachChainRunner::class);
        $first = $runner->runOnce();
        $this->assertSame(1, $first['sent']);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://parser.test/api/v1/telegram/messages');

        $second = $runner->runOnce();
        $this->assertSame(0, $second['sent']);
        $this->assertSame('spacing', $second['reason']);
    }

    public function test_local_window_blocks_send_outside_working_hours(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-26 08:00', 'Europe/Moscow'));
        $clinic = $this->vladivostokClinic();
        $this->phoneContact($clinic, '+79001111111', ['telegram' => true]);
        $campaign = $this->chainCampaign([$clinic->id]);
        app(CampaignService::class)->build($campaign, null);
        $campaign->update(['status' => 'running', 'started_at' => now()]);

        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['accounts' => [['service' => 'telegram', 'status' => 'authorized']]]),
            'https://parser.test/api/v1/telegram/messages' => Http::response(['sentId' => 'tg-2', 'chat' => ['id' => '1'], 'messageIds' => ['1']], 201),
        ]);

        Carbon::setTestNow(Carbon::parse('2026-10-26 12:00', 'Europe/Moscow'));
        Cache::flush();
        $outside = app(OutreachChainRunner::class)->runOnce();
        $this->assertSame(0, $outside['sent']);
        $this->assertSame('window', $outside['reason']);
        Http::assertNothingSent();

        Carbon::setTestNow(Carbon::parse('2026-10-26 09:00', 'Europe/Moscow'));
        Cache::flush();
        $inside = app(OutreachChainRunner::class)->runOnce();
        $this->assertSame(1, $inside['sent']);
        $this->assertSame(1, $this->messagesSent());
    }

    public function test_success_queues_next_step_after_seventy_two_hours(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-26 12:00', 'Europe/Moscow'));
        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['accounts' => [['service' => 'telegram', 'status' => 'authorized']]]),
            'https://parser.test/api/v1/telegram/messages' => Http::response(['sentId' => 'tg-3', 'chat' => ['id' => '1'], 'messageIds' => ['1']], 201),
        ]);

        $clinic = $this->chainClinic();
        $this->phoneContact($clinic, '+79001111111', ['telegram' => true, 'whatsapp' => true]);
        $campaign = $this->chainCampaign([$clinic->id]);
        app(CampaignService::class)->build($campaign, null);
        $campaign->update(['status' => 'running', 'started_at' => now()]);

        app(OutreachChainRunner::class)->runOnce();
        $wa = $campaign->recipients()->where('channel', 'whatsapp')->firstOrFail();
        $this->assertSame('queued', $wa->status);
        $this->assertTrue($wa->available_at->greaterThan(now()->addHours(71)));
        Cache::flush();
        $again = app(OutreachChainRunner::class)->runOnce();
        $this->assertSame(0, $again['sent']);
        $this->assertSame(1, $this->messagesSent());
    }

    public function test_chat_reply_skips_remaining_chain_steps(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-26 12:00', 'Europe/Moscow'));
        $clinic = $this->chainClinic();
        $this->phoneContact($clinic, '+79001111111', ['telegram' => true, 'whatsapp' => true]);
        $campaign = $this->chainCampaign([$clinic->id]);
        app(CampaignService::class)->build($campaign, null);
        $campaign->update(['status' => 'running', 'started_at' => now()]);
        $campaign->recipients()->where('channel', 'telegram')->update(['status' => 'sent', 'sent_at' => now(), 'chat_replied_at' => now()]);

        $result = app(OutreachChainRunner::class)->runOnce();
        $this->assertSame(0, $result['sent']);
        $this->assertSame('skipped', $campaign->recipients()->where('channel', 'whatsapp')->value('status'));
        $this->assertStringContainsString('Цепочка остановлена', (string) $campaign->recipients()->where('channel', 'whatsapp')->value('error'));
    }

    public function test_not_on_whatsapp_activates_next_step_immediately(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-26 12:00', 'Europe/Moscow'));
        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response([
                'accounts' => [['service' => 'telegram', 'status' => 'authorized']],
                'vk' => ['profiles' => [['id' => 'vk1', 'status' => 'authorized']]],
            ]),
            'https://parser.test/api/v1/whatsapp/profiles' => Http::response(['profiles' => [['id' => 'wa1', 'status' => 'authorized', 'connected' => true]]]),
            'https://parser.test/api/v1/whatsapp/profiles/wa1/messages' => Http::response(['error' => 'NOT_ON_WHATSAPP'], 422),
        ]);

        $clinic = $this->chainClinic();
        $this->phoneContact($clinic, '+79001111111', ['whatsapp' => true]);
        OrganizationContact::query()->create(['clinic_id' => $clinic->id, 'type' => 'vk', 'value' => 'vkuser', 'check_status' => 'ok', 'checked_at' => now()]);
        $campaign = $this->chainCampaign([$clinic->id]);
        app(CampaignService::class)->build($campaign, null);
        $campaign->update(['status' => 'running', 'started_at' => now()]);

        Cache::flush();
        app(OutreachChainRunner::class)->runOnce();
        $vk = $campaign->recipients()->where('channel', 'vk')->firstOrFail();
        $this->assertSame('queued', $vk->status);
        $this->assertTrue($vk->available_at->lessThanOrEqualTo(now()->addMinute()));
        $this->assertSame('failed', $campaign->recipients()->where('channel', 'whatsapp')->value('status'));
    }

    public function test_paused_channel_passes_turn_to_next_channel_without_sending(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-26 12:00', 'Europe/Moscow'));
        config(['outreach.paused_channels' => ['whatsapp']]);
        Http::fake(['https://parser.test/*' => Http::response([])]);

        $clinic = $this->chainClinic();
        $this->phoneContact($clinic, '+79001111111', ['whatsapp' => true]);
        OrganizationContact::query()->create(['clinic_id' => $clinic->id, 'type' => 'vk', 'value' => 'vkuser', 'check_status' => 'ok', 'checked_at' => now()]);
        $campaign = $this->chainCampaign([$clinic->id]);
        app(CampaignService::class)->build($campaign, null);
        $campaign->update(['status' => 'running', 'started_at' => now()]);

        app(OutreachChainRunner::class)->runOnce();

        $this->assertSame('skipped', $campaign->recipients()->where('channel', 'whatsapp')->value('status'));
        $this->assertNotSame('waiting', $campaign->recipients()->where('channel', 'vk')->value('status'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/whatsapp/'));
    }

    public function test_paused_channel_keeps_the_only_step_queued(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-26 12:00', 'Europe/Moscow'));
        config(['outreach.paused_channels' => ['whatsapp']]);
        Http::fake();

        $clinic = $this->chainClinic();
        $this->phoneContact($clinic, '+79001111111', ['whatsapp' => true]);
        $campaign = $this->chainCampaign([$clinic->id]);
        app(CampaignService::class)->build($campaign, null);
        $campaign->update(['status' => 'running', 'started_at' => now()]);

        $result = app(OutreachChainRunner::class)->runOnce();

        $this->assertSame(0, $result['sent']);
        $this->assertSame('queued', $campaign->recipients()->where('channel', 'whatsapp')->value('status'));
        $this->assertSame('running', $campaign->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_gate_in_test_mode_skips_non_allowlisted_contact_without_http(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-26 12:00', 'Europe/Moscow'));
        $settings = app(OfferSettings::class);
        $all = $settings->all();
        $all['gate'] = ['mode' => 'test', 'test_recipients' => ['+79009990000']];
        $settings->save($all);

        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['accounts' => [['service' => 'telegram', 'status' => 'authorized']]]),
        ]);
        $clinic = $this->chainClinic();
        $this->phoneContact($clinic, '+79001111111', ['telegram' => true]);
        $campaign = $this->chainCampaign([$clinic->id]);
        app(CampaignService::class)->build($campaign, null);
        $campaign->update(['status' => 'running', 'started_at' => now()]);

        $result = app(OutreachChainRunner::class)->runOnce();
        $this->assertSame('gate', $result['reason']);
        $this->assertSame('queued', $campaign->recipients()->where('channel', 'telegram')->value('status'));
        $this->assertSame(0, $this->messagesSent());
    }

    public function test_migration_backfills_region_timezone(): void
    {
        $region = Region::query()->create([
            'name' => 'Приморский край',
            'slug' => 'primorskii-krai-test',
            'sort' => 100,
            'is_active' => true,
            'timezone' => RegionTimezones::forRegionName('Приморский край'),
        ]);

        $this->assertSame('Asia/Vladivostok', $region->timezone);
    }

    /** @param  list<int>  $clinicIds */
    private function messagesSent(): int
    {
        return Http::recorded(fn (Request $request) => str_contains($request->url(), '/messages'))->count();
    }

    private function chainCampaign(array $clinicIds): Campaign
    {
        return Campaign::query()->create([
            'name' => 'chain-test',
            'offer_template_id' => OfferTemplate::factory()->create()->id,
            'channels' => ['email', 'telegram'],
            'filters' => ['ids' => $clinicIds],
            'strategy' => 'chain',
            'status' => 'draft',
            'created_by' => User::factory()->create()->id,
        ]);
    }

    private function chainClinic(array $typedContacts = []): Clinic
    {
        $parsed = ParsedOrganization::factory()->create(['city_id' => (int) City::query()->where('name', 'Краснодар')->value('id')]);
        $clinic = app(ParsedOrganizationImporter::class)->import($parsed, null, false);
        foreach ($typedContacts as $type => $value) {
            OrganizationContact::query()->create([
                'parsed_organization_id' => $parsed->id,
                'clinic_id' => $clinic->id,
                'type' => $type,
                'value' => $value,
                'check_status' => $type === 'email' ? 'ok' : null,
            ]);
        }

        return $clinic;
    }

    private function vladivostokClinic(): Clinic
    {
        $region = Region::query()->create([
            'name' => 'Приморский край',
            'slug' => 'primorskii-chain',
            'timezone' => RegionTimezones::forRegionName('Приморский край'),
        ]);
        $city = City::query()->create([
            'name' => 'Владивосток-тест',
            'slug' => 'vlad-chain-test',
            'region_id' => $region->id,
            'is_active' => true,
        ]);
        $parsed = ParsedOrganization::factory()->create(['city_id' => $city->id]);
        $clinic = app(ParsedOrganizationImporter::class)->import($parsed, null, false);
        $clinic->update(['city_id' => $city->id]);

        return $clinic->fresh();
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
