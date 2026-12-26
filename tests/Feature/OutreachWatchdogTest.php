<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\City;
use App\Models\Clinic;
use App\Models\OfferTemplate;
use App\Models\OrganizationContact;
use App\Models\OutreachMessage;
use App\Models\ParsedOrganization;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Offers\CampaignService;
use App\Services\Offers\OutreachWatchdog;
use App\Services\Parser\ParsedOrganizationImporter;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class OutreachWatchdogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-10-26 14:00', 'Europe/Moscow'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_unanswered_clinic_is_reported_once(): void
    {
        $admin = User::factory()->create(['role' => 'superadmin', 'status' => 'active']);
        $this->message($this->recipient(), 'in', 'Пришлите ссылку');
        Carbon::setTestNow(now()->addHour());

        app(OutreachWatchdog::class)->run();
        app(OutreachWatchdog::class)->run();

        $this->assertSame(1, UserNotification::query()->where('user_id', $admin->id)->where('type', 'outreach_watch')->where('title', 'like', 'Клиники ждут%')->count());
    }

    public function test_answered_clinic_is_not_reported(): void
    {
        User::factory()->create(['role' => 'superadmin', 'status' => 'active']);
        $recipient = $this->recipient();
        $this->message($recipient, 'in', 'Пришлите ссылку');
        $this->message($recipient, 'out', 'Вот ссылка');
        Carbon::setTestNow(now()->addHour());

        app(OutreachWatchdog::class)->run();

        $this->assertSame(0, UserNotification::query()->where('title', 'like', 'Клиники ждут%')->count());
    }

    private function message(CampaignRecipient $recipient, string $direction, string $text): void
    {
        OutreachMessage::query()->create([
            'campaign_recipient_id' => $recipient->id,
            'clinic_id' => $recipient->clinic_id,
            'channel' => 'telegram',
            'direction' => $direction,
            'text' => $text,
            'status' => $direction === 'in' ? 'received' : 'sent',
        ]);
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
            'name' => 'watch',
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
