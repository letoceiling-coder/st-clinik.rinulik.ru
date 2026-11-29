<?php

namespace Tests\Feature;

use App\Services\Integrations\IntegrationChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IntegrationOpenRouterCheckTest extends TestCase
{
    use RefreshDatabase;

    public function test_embedding_model_is_taken_from_embeddings_catalog(): void
    {
        config([
            'services.openrouter.api_key' => 'test-key',
            'services.openrouter.base_url' => 'https://openrouter.test/api/v1',
            'services.openrouter.chat_model' => 'openai/gpt-4o-mini',
            'services.openrouter.embedding_model' => 'openai/text-embedding-3-small',
        ]);

        Http::fake([
            'https://openrouter.test/api/v1/key' => Http::response([
                'data' => ['label' => 'test', 'usage' => 0, 'limit' => null],
            ]),
            'https://openrouter.test/api/v1/models' => Http::response([
                'data' => [['id' => 'openai/gpt-4o-mini']],
            ]),
            'https://openrouter.test/api/v1/embeddings/models' => Http::response([
                'data' => [['id' => 'openai/text-embedding-3-small']],
            ]),
        ]);

        $result = app(IntegrationChecker::class)->check('openrouter');

        $this->assertTrue($result->ok, $result->message);
    }

    public function test_missing_embedding_model_fails_the_check(): void
    {
        config([
            'services.openrouter.api_key' => 'test-key',
            'services.openrouter.base_url' => 'https://openrouter.test/api/v1',
            'services.openrouter.chat_model' => 'openai/gpt-4o-mini',
            'services.openrouter.embedding_model' => 'openai/text-embedding-3-small',
        ]);

        Http::fake([
            'https://openrouter.test/api/v1/key' => Http::response([
                'data' => ['label' => 'test', 'usage' => 0, 'limit' => null],
            ]),
            'https://openrouter.test/api/v1/models' => Http::response([
                'data' => [['id' => 'openai/gpt-4o-mini']],
            ]),
            'https://openrouter.test/api/v1/embeddings/models' => Http::response([
                'data' => [['id' => 'openai/text-embedding-ada-002']],
            ]),
        ]);

        $result = app(IntegrationChecker::class)->check('openrouter');

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('text-embedding-3-small', collect($result->details)->pluck('value')->implode(' '));
    }
}
