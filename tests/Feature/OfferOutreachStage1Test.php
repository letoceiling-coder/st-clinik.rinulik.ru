<?php

namespace Tests\Feature;

use App\Models\CampaignRecipient;
use App\Models\City;
use App\Models\Offer;
use App\Models\OfferTemplate;
use App\Models\OrganizationContact;
use App\Models\OutreachMessage;
use App\Models\ParsedOrganization;
use App\Models\ParserEvent;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Offers\MessengerEventHandler;
use App\Services\Offers\OfferDispatchService;
use App\Services\Offers\OfferService;
use App\Services\Parser\ParsedOrganizationImporter;
use App\Services\Parser\ParsedOrganizationStore;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Concerns\SetsOutreachGateLive;
use Tests\TestCase;

class OfferOutreachStage1Test extends TestCase
{
    use RefreshDatabase;
    use SetsOutreachGateLive;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
    }

    public function test_contact_for_prefers_valid_over_service_telegram(): void
    {
        $offer = $this->offerWithContacts([
            'telegram' => 'https://t.me/mapsyandex',
        ], ['telegram' => '@realclinic']);
        $contact = app(OfferDispatchService::class)->channels($offer);
        $tg = collect($contact)->firstWhere('key', 'telegram');
        $this->assertSame('@realclinic', $tg['contact'] ?? null);
    }

    public function test_send_rejects_service_contact(): void
    {
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'key']);
        Http::fake(['https://parser.test/*' => Http::response(['peer' => ['type' => 'user']])]);
        $offer = $this->offerWithContacts(['telegram' => 'https://t.me/mapsyandex']);
        $admin = $this->admin();

        $this->expectException(RuntimeException::class);
        app(OfferDispatchService::class)->send($offer, 'telegram', $admin, 'https://t.me/mapsyandex');
    }

    public function test_sync_contacts_skips_service_vk(): void
    {
        $item = [
            'id' => 'uuid-svc',
            'externalId' => 'svc-vk',
            'source' => 'yandex',
            'name' => 'Сервис ВК',
            'city' => 'Краснодар',
            'categories' => ['Стоматологическая клиника'],
            'address' => 'ул. 1',
            'phones' => ['+79001112233'],
            'website' => null,
            'rating' => 4,
            'reviewCount' => 1,
            'coordinates' => ['lat' => 45.0, 'lon' => 39.0],
            'sourceUrl' => 'https://yandex.ru/maps/org/x/svc-vk/',
            'updatedAt' => now()->toIso8601String(),
            'socials' => [['type' => 'vk', 'url' => 'https://vk.com/yandex.maps']],
        ];
        app(ParsedOrganizationStore::class)->upsert([$item]);
        $parsed = ParsedOrganization::query()->where('external_id', 'svc-vk')->firstOrFail();
        $this->assertDatabaseMissing('organization_contacts', [
            'parsed_organization_id' => $parsed->id,
            'type' => 'vk',
            'value' => 'https://vk.com/yandex.maps',
        ]);
    }

    public function test_flag_contacts_apply_marks_service(): void
    {
        $contact = OrganizationContact::query()->create([
            'type' => 'telegram',
            'value' => 'https://t.me/mapsyandex',
            'source' => 'manual',
        ]);
        Artisan::call('outreach:flag-contacts', ['--apply' => true]);
        $contact->refresh();
        $this->assertSame('service', $contact->check_status);
        $this->assertTrue($contact->do_not_contact);
    }

    public function test_flag_contacts_dry_run_unchanged(): void
    {
        $contact = OrganizationContact::query()->create([
            'type' => 'telegram',
            'value' => 'https://t.me/mapsyandex',
            'source' => 'manual',
        ]);
        Artisan::call('outreach:flag-contacts');
        $contact->refresh();
        $this->assertNull($contact->check_status);
    }

    public function test_test_send_page_renders(): void
    {
        $this->actingAs($this->admin())->get('/admin/offers/test-send')
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Admin/OfferTestSend'));
    }

    public function test_preview_returns_count_and_limit(): void
    {
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'key']);
        Http::fake(['https://parser.test/api/v1/telegram/resolve*' => Http::response(['peer' => ['type' => 'user']])]);
        $offer = $this->offerWithContacts([], ['telegram' => '@clinic']);
        $response = $this->actingAs($this->admin())->postJson('/admin/offers/test-send/preview', [
            'offer_id' => $offer->id,
            'channel' => 'telegram',
            'recipient' => '@clinic',
        ]);
        $response->assertOk()->assertJsonPath('text.limit', 4096)->assertJsonStructure(['text' => ['count'], 'check' => ['status']]);
    }

    public function test_test_send_creates_outreach_without_campaign_recipient(): void
    {
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'key']);
        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['accounts' => [['service' => 'telegram', 'status' => 'authorized']]]),
            'https://parser.test/api/v1/telegram/resolve*' => Http::response(['peer' => ['type' => 'user']]),
            'https://parser.test/api/v1/telegram/messages' => Http::response([
                'sentId' => 'ts1',
                'chat' => ['id' => '77'],
                'messageIds' => ['1'],
            ], 201),
        ]);
        $offer = $this->offerWithContacts([], ['telegram' => '@clinic']);
        $admin = $this->admin();
        $this->allowOutreachTestRecipients('@clinic');

        $this->actingAs($admin)->post('/admin/offers/test-send', [
            'offer_id' => $offer->id,
            'channel' => 'telegram',
            'recipient' => '@clinic',
        ])->assertSessionHas('success');

        $message = OutreachMessage::query()->where('is_test', true)->where('direction', 'out')->sole();
        $this->assertSame('sent', $message->status);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://parser.test/api/v1/telegram/messages' && ($r['clientRef'] ?? '') === 'test:'.$message->id);
        $this->assertSame(0, CampaignRecipient::query()->count());
    }

    public function test_test_send_rejects_over_limit_text(): void
    {
        $offer = $this->offerWithContacts([], ['telegram' => '@clinic']);
        $long = str_repeat('а', 4100);
        $this->actingAs($this->admin())->post('/admin/offers/test-send', [
            'offer_id' => $offer->id,
            'channel' => 'telegram',
            'recipient' => '@clinic',
            'custom_text' => $long,
        ])->assertSessionHas('error', fn (string $m) => str_contains($m, 'длиннее лимита'));
    }

    public function test_inbound_test_reply_without_notifications(): void
    {
        $offer = $this->offerWithContacts([], ['telegram' => '@clinic']);
        $out = OutreachMessage::query()->create([
            'offer_id' => $offer->id,
            'clinic_id' => $offer->clinic_id,
            'channel' => 'telegram',
            'direction' => 'out',
            'chat_id' => '99',
            'status' => 'sent',
            'is_test' => true,
        ]);
        $event = ParserEvent::query()->create([
            'event_id' => 'te1',
            'type' => 'message.reply',
            'source' => 'webhook',
            'payload' => [
                'type' => 'message.reply',
                'data' => [
                    'chat' => ['id' => '99'],
                    'message' => ['id' => '2', 'text' => 'Ок', 'outgoing' => false],
                    'inReplyTo' => ['clientRef' => 'test:'.$out->id],
                ],
            ],
        ]);
        app(MessengerEventHandler::class)->handle($event);
        $this->assertDatabaseHas('outreach_messages', ['direction' => 'in', 'is_test' => true, 'text' => 'Ок']);
        $this->assertSame(0, UserNotification::query()->count());
    }

    /** @param array<string, string> $skip @param array<string, string> $use */
    private function offerWithContacts(array $skip, array $use = []): Offer
    {
        $parsed = ParsedOrganization::factory()->create(['city_id' => (int) City::query()->where('name', 'Краснодар')->value('id')]);
        $clinic = app(ParsedOrganizationImporter::class)->import($parsed, null, false);
        foreach ($skip as $type => $value) {
            OrganizationContact::query()->create([
                'parsed_organization_id' => $parsed->id,
                'clinic_id' => $clinic->id,
                'type' => $type,
                'value' => $value,
            ]);
        }
        foreach ($use as $type => $value) {
            OrganizationContact::query()->create([
                'parsed_organization_id' => $parsed->id,
                'clinic_id' => $clinic->id,
                'type' => $type,
                'value' => $value,
            ]);
        }

        return app(OfferService::class)->createFor($clinic, OfferTemplate::factory()->create());
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['role' => 'superadmin', 'status' => 'active'])->save();

        return $admin;
    }
}
