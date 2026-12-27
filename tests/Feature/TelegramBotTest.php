<?php

namespace Tests\Feature;

use App\Models\City;
use App\Models\OfferTemplate;
use App\Models\OutreachMessage;
use App\Models\ParsedOrganization;
use App\Models\StopListEntry;
use App\Models\TelegramBotAdmin;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Offers\OfferService;
use App\Services\Parser\ParsedOrganizationImporter;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TelegramBotTest extends TestCase
{
    use RefreshDatabase;

    private int $updateId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
        config([
            'services.telegram_bot.token' => '1:test-token',
            'services.telegram_bot.webhook_secret' => 'wh-secret',
            'services.parser_ai.base_url' => 'https://parser.test',
            'services.parser_ai.api_key' => 'pai_test',
        ]);
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []]),
            'https://parser.test/api/v1/connect-links' => Http::response(['url' => 'https://parser.test/c/abc']),
        ]);
    }

    public function test_webhook_requires_the_secret(): void
    {
        $this->postJson('/webhooks/telegram-bot', $this->update('/auth_admin'))->assertForbidden();
        $this->postJson('/webhooks/telegram-bot', $this->update('/auth_admin'), ['X-Telegram-Bot-Api-Secret-Token' => 'wrong'])->assertForbidden();

        $this->assertSame(0, TelegramBotAdmin::query()->count());
    }

    public function test_connect_link_is_given_only_after_approval(): void
    {
        $admin = $this->superadmin();

        $this->command('/links');
        $this->command('/auth_admin');

        $request = TelegramBotAdmin::query()->firstOrFail();
        $this->assertSame(TelegramBotAdmin::PENDING, $request->status);
        $this->assertSame(1, UserNotification::query()->where('user_id', $admin->id)->where('type', 'telegram_bot_request')->count());
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'connect-links'));

        $this->actingAs($admin)->post("/admin/telegram-bot/{$request->id}", ['status' => 'approved'])->assertRedirect();
        $this->assertSame(TelegramBotAdmin::APPROVED, $request->refresh()->status);

        $this->command('/links');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'sendMessage') && str_contains((string) $r['text'], 'https://parser.test/c/abc'));
    }

    public function test_only_superadmin_decides(): void
    {
        $this->command('/auth_admin');
        $request = TelegramBotAdmin::query()->firstOrFail();

        $this->actingAs(User::factory()->create())->post("/admin/telegram-bot/{$request->id}", ['status' => 'approved']);

        $this->assertSame(TelegramBotAdmin::PENDING, $request->refresh()->status);
    }

    public function test_admin_notification_reaches_the_bot_once_without_full_phone(): void
    {
        $first = $this->superadmin();
        $second = $this->superadmin();
        TelegramBotAdmin::query()->create(['chat_id' => '100', 'status' => TelegramBotAdmin::APPROVED, 'requested_at' => now()]);

        foreach ([$first, $second] as $user) {
            UserNotification::query()->create(['user_id' => $user->id, 'type' => 'x', 'title' => 'Клиника ждёт', 'body' => 'Позвоните +7 (900) 123-45-67', 'url' => '/crm/dialogs']);
        }

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => str_contains((string) $r['text'], '***-4567') && ! str_contains((string) $r['text'], '123-45'));
    }

    public function test_status_shows_which_channels_are_really_connected(): void
    {
        TelegramBotAdmin::query()->create(['chat_id' => '100', 'status' => TelegramBotAdmin::APPROVED, 'requested_at' => now()]);
        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['max' => [['id' => 'max1', 'status' => 'authorized']]]),
            'https://parser.test/api/v1/telegram/status' => Http::response(['connected' => false]),
            'https://parser.test/api/v1/whatsapp/profiles' => Http::response(['profiles' => [['id' => 'wa1', 'status' => 'disconnected', 'connected' => false]]]),
        ]);

        $this->command('/status');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'sendMessage')
            && (string) $r['text'] === "Telegram: не подключён\nWhatsApp: не подключён\nMAX: подключён\nВКонтакте: не подключён");
    }

    public function test_client_path_simulation_does_not_touch_real_data(): void
    {
        config(['services.openrouter.api_key' => 'or_test']);
        TelegramBotAdmin::query()->create(['chat_id' => '100', 'status' => TelegramBotAdmin::APPROVED, 'requested_at' => now()]);
        $parsed = ParsedOrganization::factory()->create(['city_id' => (int) City::query()->where('name', 'Краснодар')->value('id')]);
        app(OfferService::class)->createFor(app(ParsedOrganizationImporter::class)->import($parsed, null, false), OfferTemplate::factory()->create());

        // Как на проде: демо-входы выключены.
        config(['demo.enabled' => false]);

        $this->command('/test');
        $this->command('Присылайте, да');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'sendMessage') && str_contains((string) $r['text'], '/preview'));
        $this->command('Нам это не интересно');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'sendVideo'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'sendMessage') && str_contains((string) $r['text'], 'Это отказ'));
        $this->assertSame(0, OutreachMessage::query()->count());
        $this->assertSame(0, StopListEntry::query()->count());
    }

    private function command(string $text): void
    {
        $this->postJson('/webhooks/telegram-bot', $this->update($text), ['X-Telegram-Bot-Api-Secret-Token' => 'wh-secret'])->assertOk();
    }

    /** @return array<string, mixed> */
    private function update(string $text): array
    {
        return [
            'update_id' => ++$this->updateId,
            'message' => ['text' => $text, 'chat' => ['id' => 100, 'type' => 'private'], 'from' => ['first_name' => 'Игорь']],
        ];
    }

    private function superadmin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['role' => 'superadmin', 'status' => 'active'])->save();

        return $admin;
    }
}
