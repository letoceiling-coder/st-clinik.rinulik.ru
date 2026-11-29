<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessParserEvent;
use App\Models\ParserEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ParserWebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse|Response
    {
        $secret = (string) config('services.parser_ai.webhook_secret');
        if ($secret === '') {
            return response()->json(['error' => 'webhook not configured'], 503);
        }

        $signature = (string) $request->header('X-Parser-Signature', '');
        $timestamp = (string) $request->header('X-Parser-Timestamp', '');
        if ($signature === '' || $timestamp === '') {
            return response()->json(['error' => 'unauthorized'], 401);
        }

        $ts = (int) $timestamp;
        if ($ts > 1_000_000_000_000) {
            $ts = (int) floor($ts / 1000);
        }
        if (abs(now()->timestamp - $ts) > 300) {
            return response()->json(['error' => 'stale timestamp'], 401);
        }

        $raw = $request->getContent();
        $expected = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$raw, $secret);
        if (! hash_equals($expected, $signature)) {
            return response()->json(['error' => 'invalid signature'], 401);
        }

        $payload = json_decode($raw, true);
        if (! is_array($payload)) {
            return response()->json(['error' => 'invalid body'], 400);
        }

        $eventId = (string) ($payload['id'] ?? $request->header('X-Parser-Event-Id', ''));
        if ($eventId === '') {
            return response()->json(['error' => 'missing event id'], 400);
        }

        $existing = ParserEvent::query()->where('event_id', $eventId)->first();
        if ($existing !== null) {
            return response()->json(['ok' => true, 'duplicate' => true]);
        }

        $row = ParserEvent::query()->create([
            'event_id' => $eventId,
            'seq' => isset($payload['seq']) ? (int) $payload['seq'] : null,
            'type' => (string) ($payload['type'] ?? $request->header('X-Parser-Event', 'unknown')),
            'source' => 'webhook',
            'payload' => $payload,
        ]);

        ProcessParserEvent::dispatch($row->id);

        return response()->json(['ok' => true]);
    }
}
