<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MessengerIntegrationPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
    }

    public function test_messengers_page_renders_with_fake_connections(): void
    {
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'pai_test']);
        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['accounts' => [['service' => 'telegram', 'status' => 'authorized', 'label' => 'TG']]]),
            'https://parser.test/api/v1/webhook' => Http::response(['webhook' => ['url' => 'https://parser.test/hook', 'enabled' => true, 'stats' => ['delivered24h' => 1, 'failed' => 0, 'pending' => 0]]]),
            'https://parser.test/api/v1/max/profiles' => Http::response(['profiles' => []]),
            'https://parser.test/api/v1/vk/profiles' => Http::response(['profiles' => []]),
        ]);

        $admin = $this->admin();
        $this->actingAs($admin)->get('/admin/integrations/messengers')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/Messengers')->where('configured', true));
    }

    public function test_messengers_page_survives_parser_500(): void
    {
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'pai_test']);
        Http::fake(['https://parser.test/*' => Http::response(['error' => 'fail'], 500)]);

        $this->actingAs($this->admin())->get('/admin/integrations/messengers')->assertOk()
            ->assertInertia(fn ($page) => $page->where('error', fn ($e) => $e !== null && $e !== ''));
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['role' => 'superadmin', 'status' => 'active'])->save();

        return $admin;
    }
}
