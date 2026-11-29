<?php

namespace Tests\Feature;

use App\Jobs\ProcessParserEvent;
use App\Models\ParserEvent;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ParserWebhookSignatureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
    }

    public function test_valid_signature_stores_event_and_dispatches_handler(): void
    {
        Queue::fake();
        config(['services.parser_ai.webhook_secret' => 'whsec-test']);
        $body = json_encode([
            'id' => 'evt-1',
            'type' => 'message.reply',
            'seq' => 1,
            'data' => ['message' => ['outgoing' => true]],
        ], JSON_THROW_ON_ERROR);
        $ts = (string) now()->timestamp;
        $sig = 'sha256='.hash_hmac('sha256', $ts.'.'.$body, 'whsec-test');

        $this->postJson('/webhooks/parser', json_decode($body, true), [
            'X-Parser-Signature' => $sig,
            'X-Parser-Timestamp' => $ts,
            'X-Parser-Event' => 'message.reply',
            'X-Parser-Event-Id' => 'evt-1',
        ])->assertOk()->assertJson(['ok' => true]);

        $this->assertDatabaseHas('parser_events', ['event_id' => 'evt-1', 'source' => 'webhook']);
        Queue::assertPushed(ProcessParserEvent::class);
    }

    public function test_wrong_signature_returns_401(): void
    {
        config(['services.parser_ai.webhook_secret' => 'whsec-test']);
        $body = ['id' => 'evt-2', 'type' => 'ping'];
        $ts = (string) now()->timestamp;

        $this->postJson('/webhooks/parser', $body, [
            'X-Parser-Signature' => 'sha256=bad',
            'X-Parser-Timestamp' => $ts,
        ])->assertUnauthorized();
        $this->assertDatabaseMissing('parser_events', ['event_id' => 'evt-2']);
    }

    public function test_stale_timestamp_returns_401(): void
    {
        config(['services.parser_ai.webhook_secret' => 'whsec-test']);
        $body = json_encode(['id' => 'evt-3', 'type' => 'ping'], JSON_THROW_ON_ERROR);
        $ts = (string) (now()->timestamp - 400);
        $sig = 'sha256='.hash_hmac('sha256', $ts.'.'.$body, 'whsec-test');

        $this->postJson('/webhooks/parser', json_decode($body, true), [
            'X-Parser-Signature' => $sig,
            'X-Parser-Timestamp' => $ts,
        ])->assertUnauthorized();
    }

    public function test_duplicate_event_id_returns_ok_without_second_row(): void
    {
        config(['services.parser_ai.webhook_secret' => 'whsec-test']);
        ParserEvent::query()->create([
            'event_id' => 'evt-dup',
            'type' => 'message.reply',
            'source' => 'webhook',
            'payload' => ['id' => 'evt-dup'],
        ]);
        $body = json_encode(['id' => 'evt-dup', 'type' => 'message.reply'], JSON_THROW_ON_ERROR);
        $ts = (string) now()->timestamp;
        $sig = 'sha256='.hash_hmac('sha256', $ts.'.'.$body, 'whsec-test');

        $this->postJson('/webhooks/parser', json_decode($body, true), [
            'X-Parser-Signature' => $sig,
            'X-Parser-Timestamp' => $ts,
        ])->assertOk()->assertJson(['duplicate' => true]);

        $this->assertSame(1, ParserEvent::query()->where('event_id', 'evt-dup')->count());
    }

    public function test_blank_secret_returns_503(): void
    {
        config(['services.parser_ai.webhook_secret' => null]);
        $this->postJson('/webhooks/parser', ['id' => 'x'])->assertStatus(503);
    }
}
