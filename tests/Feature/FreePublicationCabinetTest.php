<?php

namespace Tests\Feature;

use App\Models\City;
use App\Models\Clinic;
use App\Models\Organization;
use App\Models\Tariff;
use App\Models\User;
use App\Services\Monetization\ClinicSubscriptionService;
use Database\Seeders\FoundationSeeder;
use Database\Seeders\TariffSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class FreePublicationCabinetTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Clinic $clinic;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
        $this->seed(TariffSeeder::class);

        $this->owner = User::factory()->create(['role' => 'clinic_owner', 'status' => 'active']);
        $organization = Organization::create(['owner_id' => $this->owner->id, 'name' => 'Free org']);
        $this->clinic = Clinic::create([
            'organization_id' => $organization->id,
            'city_id' => City::query()->firstOrFail()->id,
            'name' => 'Free clinic',
            'slug' => 'free-clinic-'.uniqid(),
            'address' => 'Test',
            'status' => 'published',
        ]);
    }

    public function test_clinic_without_subscription_is_not_limited(): void
    {
        $subscriptions = app(ClinicSubscriptionService::class);

        $this->assertTrue($subscriptions->canAddDoctor($this->clinic)['ok']);
        $this->assertTrue($subscriptions->canAddBranch($this->clinic, 1)['ok']);
        $this->assertTrue($subscriptions->featureEnabled($this->clinic, Tariff::FEATURE_PROMOTIONS));
    }

    public function test_free_subscription_has_no_term_in_cabinet_and_hides_nothing_when_over(): void
    {
        $subscriptions = app(ClinicSubscriptionService::class);
        $base = Tariff::query()->where('slug', 'base')->firstOrFail();
        $subscription = $subscriptions->activate($this->clinic, $base, null, now(), now()->addDays(7));

        $this->assertSame([], $subscriptions->subscriptionsNeedingReminder(7));

        foreach (['/clinic-cabinet', '/clinic-cabinet/payments'] as $url) {
            $this->actingAs($this->owner)->get($url)->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->where('subscription', null));
        }

        $subscription->update(['ends_at' => now()->subDay()]);
        $subscriptions->expireDueSubscriptions();

        $this->assertSame('published', $this->clinic->fresh()->status);
    }
}
