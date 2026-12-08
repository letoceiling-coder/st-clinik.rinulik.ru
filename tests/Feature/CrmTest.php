<?php

namespace Tests\Feature;

use App\Jobs\CheckOutreachContactsJob;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\City;
use App\Models\Clinic;
use App\Models\OfferTemplate;
use App\Models\OrganizationContact;
use App\Models\OutreachGroup;
use App\Models\OutreachMessage;
use App\Models\ParsedOrganization;
use App\Models\Region;
use App\Models\User;
use App\Services\Offers\OfferService;
use App\Services\Parser\ParsedOrganizationImporter;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CrmTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
        Queue::fake();
    }

    public function test_index_renders_with_filters_and_counts(): void
    {
        $clinic = $this->ownerlessClinic();
        $clinic->update(['outreach_status' => 'ready']);
        OrganizationContact::query()->create([
            'clinic_id' => $clinic->id,
            'type' => 'phone',
            'value' => '+79001112233',
            'presence' => ['telegram' => ['exists' => true, 'checked_at' => now()->toIso8601String()]],
        ]);

        $region = Region::query()->create(['name' => 'Краснодарский край', 'slug' => 'crm-test-region']);
        City::query()->whereKey($clinic->city_id)->update(['region_id' => $region->id]);

        $this->actingAs($this->manager())
            ->get('/crm?status[]=ready&channel[]=telegram&region_id='.$region->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Crm/Index')
                ->has('status_counts')
                ->where('clinics.data.0.id', $clinic->id));
    }

    public function test_filter_total_respects_status_filter(): void
    {
        $ready = $this->ownerlessClinic();
        $ready->update(['outreach_status' => 'ready']);
        $other = $this->ownerlessClinic();
        $other->update(['outreach_status' => 'unchecked']);

        $this->actingAs($this->manager())
            ->get('/crm?status[]=ready')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filter_total', 1)
                ->where('clinics.data.0.id', $ready->id));
    }

    public function test_user_without_permission_gets_403(): void
    {
        $user = User::factory()->create(['role' => 'user', 'status' => 'active']);
        $this->actingAs($user)->get('/crm')->assertForbidden();
    }

    public function test_show_renders_timeline_with_inbound_message(): void
    {
        $clinic = $this->ownerlessClinic();
        OutreachMessage::query()->create([
            'clinic_id' => $clinic->id,
            'direction' => 'in',
            'channel' => 'telegram',
            'text' => 'Здравствуйте',
            'status' => 'delivered',
        ]);

        $this->actingAs($this->manager())
            ->get('/crm/clinics/'.$clinic->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Crm/Show')
                ->where('clinic.id', $clinic->id)
                ->has('timeline', 1));
    }

    public function test_group_create_attach_detach(): void
    {
        $clinic = $this->ownerlessClinic();
        $admin = $this->manager();

        $this->actingAs($admin)->post('/crm/groups', ['name' => 'Тестовая'])->assertRedirect();
        $group = OutreachGroup::query()->where('name', 'Тестовая')->firstOrFail();

        $this->actingAs($admin)->post('/crm/groups/'.$group->id.'/clinics', ['clinic_ids' => [$clinic->id]])->assertRedirect();
        $this->assertTrue($group->clinics()->whereKey($clinic->id)->exists());

        $this->actingAs($admin)->delete('/crm/groups/'.$group->id.'/clinics', ['clinic_ids' => [$clinic->id]])->assertRedirect();
        $this->assertFalse($group->fresh()->clinics()->whereKey($clinic->id)->exists());
    }

    public function test_launch_selected_creates_running_chain_and_skips_busy_clinic(): void
    {
        $a = $this->ownerlessClinic(['email' => 'a@example.com']);
        $b = $this->ownerlessClinic(['email' => 'b@example.com']);
        $template = OfferTemplate::factory()->create(['is_active' => true]);

        $running = Campaign::query()->create([
            'name' => 'busy',
            'offer_template_id' => $template->id,
            'channels' => ['email'],
            'filters' => ['ids' => [$b->id]],
            'strategy' => 'chain',
            'status' => 'running',
            'created_by' => User::factory()->create()->id,
        ]);
        CampaignRecipient::query()->create([
            'campaign_id' => $running->id,
            'clinic_id' => $b->id,
            'offer_id' => app(OfferService::class)->createFor($b, $template)->id,
            'channel' => 'email',
            'contact' => 'b@example.com',
            'status' => 'queued',
        ]);

        $this->actingAs($this->manager())->post('/crm/launch', [
            'offer_template_id' => $template->id,
            'scope' => 'selected',
            'clinic_ids' => [$a->id, $b->id],
        ])->assertRedirect();

        $campaign = Campaign::query()->where('strategy', 'chain')->where('name', 'like', 'CRM:%')->latest('id')->firstOrFail();
        $this->assertSame('running', $campaign->status);
        $this->assertSame('queued', $campaign->recipients()->where('clinic_id', $a->id)->value('status'));
        $this->assertNull($campaign->recipients()->where('clinic_id', $b->id)->first());
    }

    public function test_check_contacts_dispatches_job(): void
    {
        $clinic = $this->ownerlessClinic();
        $this->actingAs($this->manager())->post('/crm/check-contacts', ['clinic_ids' => [$clinic->id]])->assertRedirect();
        Queue::assertPushed(CheckOutreachContactsJob::class, fn (CheckOutreachContactsJob $job) => in_array($clinic->id, $job->clinicIds, true));
    }

    public function test_stop_chain_skips_pending_and_refreshes_status(): void
    {
        $clinic = $this->ownerlessClinic();
        $template = OfferTemplate::factory()->create();
        $campaign = Campaign::query()->create([
            'name' => 'c',
            'offer_template_id' => $template->id,
            'channels' => ['telegram'],
            'filters' => ['ids' => [$clinic->id]],
            'strategy' => 'chain',
            'status' => 'running',
            'created_by' => User::factory()->create()->id,
        ]);
        CampaignRecipient::query()->create([
            'campaign_id' => $campaign->id,
            'clinic_id' => $clinic->id,
            'offer_id' => app(OfferService::class)->createFor($clinic, OfferTemplate::factory()->create())->id,
            'channel' => 'telegram',
            'contact' => '+79001112233',
            'status' => 'waiting',
        ]);
        $clinic->update(['outreach_status' => 'queued']);

        $this->actingAs($this->manager())->post('/crm/clinics/'.$clinic->id.'/stop-chain')->assertRedirect();
        $this->assertSame('skipped', CampaignRecipient::query()->where('clinic_id', $clinic->id)->value('status'));
        $this->assertNotSame('queued', $clinic->fresh()->outreach_status);
    }

    /** @param  array<string, string>  $typed */
    private function ownerlessClinic(array $typed = []): Clinic
    {
        $parsed = ParsedOrganization::factory()->create(['city_id' => (int) City::query()->where('name', 'Краснодар')->value('id')]);
        $clinic = app(ParsedOrganizationImporter::class)->import($parsed, null, false);
        foreach ($typed as $type => $value) {
            OrganizationContact::query()->create([
                'clinic_id' => $clinic->id,
                'type' => $type,
                'value' => $value,
                'check_status' => $type === 'email' ? 'ok' : null,
            ]);
        }

        return $clinic->fresh();
    }

    private function manager(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => 'superadmin', 'status' => 'active'])->save();

        return $user;
    }
}
