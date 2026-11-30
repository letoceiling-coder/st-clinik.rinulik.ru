<?php

namespace Tests\Feature;

use App\Models\PrivacyRequest;
use App\Models\User;
use App\Notifications\PrivacyRequestNotification;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PrivacyRequestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
    }

    public function test_show_page_opens(): void
    {
        $this->get(route('privacy-request.show'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('PrivacyRequest/Show'));
    }

    public function test_submit_stores_request_and_consent(): void
    {
        $this->post(route('privacy-request.store'), [
            'name' => 'Иван Петров',
            'contact' => 'ivan@example.com',
            'kind' => 'info',
            'message' => 'Прошу сообщить, какие данные обо мне хранятся.',
            'consent' => true,
        ])->assertRedirect();

        $request = PrivacyRequest::query()->first();
        $this->assertNotNull($request);
        $this->assertSame('Иван Петров', $request->name);

        $this->assertDatabaseHas('consent_records', [
            'purpose' => 'privacy_request',
            'form' => 'privacy_request',
            'subject_type' => PrivacyRequest::class,
            'subject_id' => $request->id,
        ]);
    }

    public function test_staff_are_notified_without_personal_data(): void
    {
        Notification::fake();
        $admin = User::factory()->create();
        $admin->forceFill(['role' => 'superadmin', 'status' => 'active'])->save();

        $this->post(route('privacy-request.store'), [
            'name' => 'Иван Петров',
            'contact' => 'ivan@example.com',
            'kind' => 'info',
            'message' => 'Секретный текст обращения',
            'consent' => true,
        ])->assertRedirect();

        Notification::assertSentTo($admin, PrivacyRequestNotification::class, function (PrivacyRequestNotification $notification) use ($admin): bool {
            $mail = $notification->toMail($admin);
            $text = $notification->toMax($admin).$mail->subject.implode(' ', $mail->introLines);

            return ! str_contains($text, 'Иван') && ! str_contains($text, 'ivan@') && ! str_contains($text, 'Секретный');
        });
    }

    public function test_submit_without_consent_is_rejected(): void
    {
        $this->from(route('privacy-request.show'))
            ->post(route('privacy-request.store'), [
                'name' => 'Иван',
                'contact' => '+79001234567',
                'kind' => 'info',
                'message' => 'Текст',
            ])
            ->assertSessionHasErrors('consent');

        $this->assertDatabaseCount('privacy_requests', 0);
    }

    public function test_honeypot_is_rejected(): void
    {
        $this->from(route('privacy-request.show'))
            ->post(route('privacy-request.store'), [
                'name' => 'Иван',
                'contact' => 'a@b.ru',
                'kind' => 'info',
                'message' => 'Текст',
                'consent' => true,
                'website' => 'spam',
            ])
            ->assertSessionHasErrors('website');

        $this->assertDatabaseCount('privacy_requests', 0);
    }

    public function test_guest_and_user_cannot_open_admin_list(): void
    {
        $this->get('/admin/privacy-requests')->assertRedirect(route('login'));

        $user = User::factory()->create(['role' => 'user', 'status' => 'active']);
        $this->actingAs($user)->get('/admin/privacy-requests')->assertForbidden();
    }

    public function test_admin_can_list_and_resolve(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['role' => 'superadmin', 'status' => 'active'])->save();

        $request = PrivacyRequest::query()->create([
            'name' => 'Анна',
            'contact' => 'a@test.ru',
            'kind' => 'delete',
            'message' => 'Прошу удалить данные',
            'ip_hash' => hash('sha256', '127.0.0.1'),
        ]);

        $this->actingAs($admin)->get('/admin/privacy-requests')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/PrivacyRequests'));

        $this->actingAs($admin)->post(route('admin.privacy-requests.resolve', $request))
            ->assertRedirect();

        $this->assertNotNull($request->fresh()->resolved_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'privacy_request.resolved',
            'subject_type' => 'PrivacyRequest',
            'subject_id' => $request->id,
        ]);
    }
}
