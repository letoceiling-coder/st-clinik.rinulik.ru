<?php

namespace Tests\Feature;

use App\Services\Offers\OutreachRateGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class OutreachRateGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_interval_blocks_then_allows(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-29 12:00:00', 'Europe/Moscow'));
        Cache::flush();
        $guard = app(OutreachRateGuard::class);
        $this->assertSame(0, $guard->wait('send', 'max'));
        $guard->hit('send', 'max');
        $this->assertGreaterThan(0, $guard->wait('send', 'max'));
        Carbon::setTestNow(now()->addSeconds(31));
        $this->assertSame(0, $guard->wait('send', 'max'));
    }

    public function test_daily_limit_blocks_until_next_day(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-29 23:00:00', 'Europe/Moscow'));
        Cache::flush();
        $guard = app(OutreachRateGuard::class);
        config(['outreach.rate_limits.send.max.daily' => 2]);
        $guard->hit('send', 'max');
        $guard->hit('send', 'max');
        $this->assertGreaterThan(0, $guard->wait('send', 'max'));
    }

    public function test_block_for_honours_parser_retry_after(): void
    {
        Cache::flush();
        $guard = app(OutreachRateGuard::class);
        $guard->blockFor('send', 'telegram', 25);
        $this->assertGreaterThanOrEqual(20, $guard->wait('send', 'telegram'));
    }
}
