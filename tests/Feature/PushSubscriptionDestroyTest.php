<?php

namespace Tests\Feature;

use App\Models\NotificationSubscription;
use App\Models\User;
use App\Services\Notifications\NotificationSubscriptionService;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PushSubscriptionDestroyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
    }

    public function test_destroy_does_not_revoke_another_users_endpoint(): void
    {
        $endpoint = 'https://push.example.test/endpoint-a';
        $victim = User::factory()->create(['status' => 'active']);
        $attacker = User::factory()->create(['status' => 'active']);
        app(NotificationSubscriptionService::class)->activateWebPush($victim, [
            'endpoint' => $endpoint,
            'keys' => ['auth' => 'a', 'p256dh' => 'b'],
        ]);

        $this->actingAs($attacker)->deleteJson(route('account.push-subscription.destroy'), [
            'endpoint' => $endpoint,
        ])->assertOk();

        $this->assertSame(
            NotificationSubscription::STATUS_ACTIVE,
            NotificationSubscription::query()
                ->where('user_id', $victim->id)
                ->where('channel', NotificationSubscription::CHANNEL_WEB_PUSH)
                ->value('status'),
        );
    }
}
