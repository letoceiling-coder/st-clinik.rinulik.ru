<?php

namespace App\Services\Offers;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class OutreachRateGuard
{
    private const TIMEZONE = 'Europe/Moscow';

    public function wait(string $kind, string $channel, bool $isReply = false): int
    {
        $blocked = $this->blockedWait($kind, $channel);
        if ($blocked > 0) {
            return $blocked;
        }

        $config = config("outreach.rate_limits.{$kind}.{$channel}");
        if (! is_array($config)) {
            return 0;
        }

        // Ответ в начатом клиникой диалоге не ждёт паузу рассылки: у него своя, короткая (reply_interval).
        $isDialog = $isReply && isset($config['reply_interval']);

        $next = $isDialog ? null : Cache::get($this->nextKey($kind, $channel));
        if (is_string($next) && Carbon::parse($next)->isFuture()) {
            return max(1, (int) ceil(now()->diffInSeconds(Carbon::parse($next))));
        }

        $minInterval = (int) ($config[$isDialog ? 'reply_interval' : 'min_interval'] ?? 0);
        $last = Cache::get($this->lastKey($kind, $channel));
        if (is_string($last) && $minInterval > 0) {
            $elapsed = (int) Carbon::parse($last)->diffInSeconds(now());
            if ($elapsed < $minInterval) {
                return $minInterval - $elapsed;
            }
        }

        $daily = $this->effectiveDaily($kind, $channel, $config);
        if ($daily > 0 && $isReply) {
            $daily += (int) ($config['reply_reserve'] ?? 0);
        }
        if ($daily > 0 && $this->usedToday($kind, $channel) >= $daily) {
            return $this->secondsUntilNextMoscowDay();
        }

        return 0;
    }

    public function hit(string $kind, string $channel): void
    {
        Cache::lock($this->lockKey($kind, $channel), 5)->block(5, function () use ($kind, $channel): void {
            Cache::put($this->lastKey($kind, $channel), now()->toIso8601String(), now()->addDays(2));
            // Случайная пауза между min_interval и max_interval, чтобы проверки не шли ровным шагом.
            $config = config("outreach.rate_limits.{$kind}.{$channel}");
            if (is_array($config) && isset($config['max_interval'])) {
                $min = (int) ($config['min_interval'] ?? 0);
                $seconds = random_int($min, max($min, (int) $config['max_interval']));
                Cache::put($this->nextKey($kind, $channel), now()->addSeconds($seconds)->toIso8601String(), now()->addSeconds($seconds + 120));
            }
            $key = $this->dailyKey($kind, $channel);
            $ttl = $this->secondsUntilNextMoscowDay() + 120;
            if (! Cache::has($key)) {
                Cache::put($key, 1, $ttl);
            } else {
                Cache::increment($key);
            }
        });
    }

    public function blockFor(string $kind, string $channel, int $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }
        Cache::put(
            $this->blockKey($kind, $channel),
            now()->addSeconds($seconds)->toIso8601String(),
            $seconds + 120,
        );
    }

    /**
     * @return array<string, array<string, array{wait: int, used_today: int, daily: int}>>
     */
    public function status(): array
    {
        $result = [];
        foreach ((array) config('outreach.rate_limits', []) as $kind => $channels) {
            if (! is_array($channels)) {
                continue;
            }
            foreach ($channels as $channel => $config) {
                if (! is_array($config)) {
                    continue;
                }
                $result[$kind][$channel] = [
                    'wait' => $this->wait($kind, $channel),
                    'used_today' => $this->usedToday($kind, (string) $channel),
                    'daily' => $this->effectiveDaily((string) $kind, (string) $channel, $config),
                ];
            }
        }

        return $result;
    }

    public function usedToday(string $kind, string $channel): int
    {
        $parser = Cache::get($this->parserKey($kind, $channel));
        if (is_array($parser) && isset($parser['used'])) {
            return (int) $parser['used'];
        }

        return (int) Cache::get($this->dailyKey($kind, $channel), 0);
    }

    public function applyParserDaily(string $kind, string $channel, int $sentToday, int $dailyLimit): void
    {
        Cache::put($this->parserKey($kind, $channel), [
            'used' => $sentToday,
            'daily' => $dailyLimit,
        ], 60);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function effectiveDaily(string $kind, string $channel, array $config): int
    {
        $parser = Cache::get($this->parserKey($kind, $channel));
        if (is_array($parser) && isset($parser['daily'])) {
            return (int) $parser['daily'];
        }

        return (int) ($config['daily'] ?? 0);
    }

    private function blockedWait(string $kind, string $channel): int
    {
        $until = Cache::get($this->blockKey($kind, $channel));
        if (! is_string($until)) {
            return 0;
        }
        $at = Carbon::parse($until);
        if ($at->isFuture()) {
            return (int) now()->diffInSeconds($at);
        }

        return 0;
    }

    public function secondsUntilNextMoscowDay(): int
    {
        $next = now(self::TIMEZONE)->addDay()->startOfDay();

        return max(1, (int) now()->diffInSeconds($next));
    }

    private function dailyKey(string $kind, string $channel): string
    {
        $day = now(self::TIMEZONE)->format('Y-m-d');

        return "outreach:rate:{$kind}:{$channel}:daily:{$day}";
    }

    private function lastKey(string $kind, string $channel): string
    {
        return "outreach:rate:{$kind}:{$channel}:last";
    }

    private function nextKey(string $kind, string $channel): string
    {
        return "outreach:rate:{$kind}:{$channel}:next";
    }

    private function blockKey(string $kind, string $channel): string
    {
        return "outreach:rate:{$kind}:{$channel}:blocked";
    }

    private function lockKey(string $kind, string $channel): string
    {
        return "outreach:rate:{$kind}:{$channel}:lock";
    }

    private function parserKey(string $kind, string $channel): string
    {
        return "outreach:rate:parser:{$kind}:{$channel}";
    }
}
