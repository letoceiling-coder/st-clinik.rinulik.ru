<?php

namespace Tests\Feature;

use App\Mail\PasswordChangedMail;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\City;
use App\Models\Clinic;
use App\Models\LoginHelpRequest;
use App\Models\Offer;
use App\Models\OfferTemplate;
use App\Models\ParsedOrganization;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use App\Services\Offers\OfferService;
use App\Services\Parser\ParsedOrganizationImporter;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\SetsOutreachGateLive;
use Tests\TestCase;

class PasswordRecoveryTest extends TestCase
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
        Queue::fake();
    }

    public function test_phone_recovery_sends_one_time_link_to_confirmed_messenger_and_resets_password(): void
    {
        Mail::fake();
        $sent = [];
        Http::fake(function ($request) use (&$sent) {
            if (str_contains($request->url(), 'parser.test')) {
                $sent[] = $request->data();
            }

            return Http::response(['id' => 'tg-1'], 201);
        });
        $owner = $this->ownerWithReply('telegram', '+79001234567');

        $this->post('/forgot-password', ['login' => '8 (900) 123-45-67'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn (string $m) => str_contains($m, 'Telegram, WhatsApp или MAX'));

        $this->assertCount(1, $sent);
        $this->assertSame('+79001234567', $sent[0]['to']);
        $this->assertStringStartsWith('auth:reset:'.$owner->id.':', $sent[0]['clientRef']);
        $this->assertMatchesRegularExpression('#/password/reset/([^?\s]+)\?email=#', $sent[0]['text']);
        preg_match('#/password/reset/([^?\s]+)\?email=#', $sent[0]['text'], $m);

        $this->post('/password/reset', ['token' => $m[1], 'email' => $owner->email, 'password' => 'NewPass123', 'password_confirmation' => 'NewPass123'])
            ->assertRedirect(route('login'));
        $this->assertTrue(Hash::check('NewPass123', (string) $owner->fresh()->password));
        Mail::assertSent(PasswordChangedMail::class, fn (PasswordChangedMail $mail) => $mail->hasTo($owner->email));
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.recovery_link_sent']);

        $this->post('/password/reset', ['token' => $m[1], 'email' => $owner->email, 'password' => 'Other1234', 'password_confirmation' => 'Other1234'])
            ->assertSessionHasErrors('email');
    }

    public function test_unconfirmed_phone_gets_the_same_answer_and_no_message(): void
    {
        Http::fake();
        $this->ownerWithReply('telegram', '+79001234567', replied: false);

        $this->post('/forgot-password', ['login' => '+7 900 123-45-67'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn (string $m) => str_contains($m, 'Если номер подтверждён'));
        $this->post('/forgot-password', ['login' => '+7 911 000-00-00'])->assertSessionHasNoErrors();

        Http::assertNothingSent();
    }

    public function test_phone_recovery_is_limited_to_three_requests_per_hour(): void
    {
        Http::fake();
        foreach (range(1, 3) as $i) {
            $this->post('/forgot-password', ['login' => '+7 911 000-00-00'])->assertSessionHasNoErrors();
        }
        $this->travel(2)->minutes();

        $this->post('/forgot-password', ['login' => '+7 911 000-00-00'])->assertSessionHasErrors('login');
    }

    public function test_unknown_email_gets_the_same_answer(): void
    {
        $this->post('/forgot-password', ['login' => 'nobody@clinic.test'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');
    }

    public function test_login_help_request_is_saved_matched_to_account_and_shown_in_admin(): void
    {
        $owner = User::factory()->create(['email' => 'owner@clinic.test', 'role' => 'clinic_owner', 'status' => 'active']);

        $this->post('/login-help', ['name' => 'Анна', 'clinic' => 'Улыбка', 'contact' => 'Owner@Clinic.test', 'message' => 'Не помню пароль'])
            ->assertSessionHasErrors('consent');
        $this->post('/login-help', ['name' => 'Анна', 'clinic' => 'Улыбка', 'contact' => 'Owner@Clinic.test', 'message' => 'Не помню пароль', 'consent' => '1'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $request = LoginHelpRequest::query()->firstOrFail();
        $this->assertSame($owner->id, $request->user_id);

        $this->actingAs($this->admin())->get(route('admin.login-help'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/LoginHelpRequests')->where('requests.data.0.user.id', $owner->id));
    }

    public function test_admin_sends_recovery_link_only_to_confirmed_contacts(): void
    {
        Notification::fake();
        $sent = [];
        Http::fake(function ($request) use (&$sent) {
            if (str_contains($request->url(), 'parser.test')) {
                $sent[] = $request->data();
            }

            return Http::response(['id' => 'tg-1'], 201);
        });
        $owner = $this->ownerWithReply('telegram', '+79001234567');
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('admin.users.show', $owner))
            ->assertInertia(fn ($page) => $page->where('recoveryContacts.0.key', 'email')->where('recoveryContacts.1.key', 'telegram:+79001234567'));

        $this->actingAs($admin)->post(route('admin.users.recovery-link', $owner), ['contact' => 'telegram:+79009999999'])
            ->assertSessionHasErrors('contact');
        $this->assertSame([], $sent);

        $this->actingAs($admin)->post(route('admin.users.recovery-link', $owner), ['contact' => 'telegram:+79001234567'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('+79001234567', $sent[0]['to']);

        $this->actingAs($admin)->post(route('admin.users.recovery-link', $owner), ['contact' => 'email'])->assertSessionHasNoErrors();
        Notification::assertSentTo($owner, ResetPasswordNotification::class);
    }

    private function ownerWithReply(string $channel, string $phone, bool $replied = true): User
    {
        $owner = User::factory()->create(['role' => 'clinic_owner', 'status' => 'active']);
        $offer = $this->offer();
        $offer->clinic->organization->forceFill(['owner_id' => $owner->id])->save();
        $campaign = Campaign::query()->create([
            'name' => 'recovery',
            'offer_template_id' => OfferTemplate::factory()->create()->id,
            'channels' => [$channel],
            'filters' => ['ids' => [$offer->clinic_id]],
            'strategy' => 'chain',
            'status' => 'running',
            'created_by' => User::factory()->create()->id,
        ]);
        CampaignRecipient::query()->create([
            'campaign_id' => $campaign->id,
            'offer_id' => $offer->id,
            'clinic_id' => $offer->clinic_id,
            'channel' => $channel,
            'contact' => $phone,
            'status' => 'sent',
            'chat_replied_at' => $replied ? now() : null,
        ]);

        return $owner->fresh();
    }

    private function offer(): Offer
    {
        $parsed = ParsedOrganization::factory()->create(['name' => 'Улыбка', 'city_id' => (int) City::query()->where('name', 'Краснодар')->value('id')]);
        /** @var Clinic $clinic */
        $clinic = app(ParsedOrganizationImporter::class)->import($parsed, null, false);

        return app(OfferService::class)->createFor($clinic, OfferTemplate::factory()->create())->load('clinic.organization');
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['role' => 'superadmin', 'status' => 'active'])->save();

        return $admin;
    }
}
