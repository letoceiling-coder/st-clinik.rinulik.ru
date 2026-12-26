<?php

namespace App\Services\Assistant;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Запросы к OpenRouter через один из прокси из настроек. Адресов может быть несколько:
 * если прокси не отвечает или OpenRouter его блокирует, берётся следующий, рабочий запоминается.
 */
class OpenRouterProxy
{
    private const CONNECT_TIMEOUT = 8;

    private const LAST_GOOD = 'openrouter:proxy:last';

    /** @return list<string> */
    public function all(?string $setting = null): array
    {
        $setting ??= (string) config('services.openrouter.proxy');

        return array_values(array_unique(array_filter((array) preg_split('/[\s,;]+/', trim($setting)))));
    }

    /**
     * @param  Closure(): PendingRequest  $request  новый запрос без прокси
     * @param  Closure(PendingRequest): Response  $send
     */
    public function send(Closure $request, Closure $send, ?string $setting = null): Response
    {
        $proxies = $this->ordered($this->all($setting));
        if ($proxies === []) {
            return $send($request());
        }

        $last = null;
        foreach ($proxies as $index => $proxy) {
            $isLast = $index === count($proxies) - 1;
            try {
                $response = $send($request()->connectTimeout(self::CONNECT_TIMEOUT)->withOptions(['proxy' => $proxy]));
            } catch (ConnectionException $e) {
                Log::warning('openrouter.proxy_failed', ['proxy' => $this->label($proxy), 'error' => 'нет соединения']);
                if ($isLast) {
                    throw $e;
                }

                continue;
            }

            if ($this->blocked($response)) {
                Log::warning('openrouter.proxy_failed', ['proxy' => $this->label($proxy), 'error' => 'HTTP '.$response->status()]);
                $last = $response;

                continue;
            }

            Cache::put(self::LAST_GOOD, md5($proxy), now()->addDay());

            return $response;
        }

        return $last;
    }

    /** Адрес без логина и пароля — для логов и админки. */
    public function label(string $proxy): string
    {
        $host = parse_url($proxy, PHP_URL_HOST);
        $port = parse_url($proxy, PHP_URL_PORT);

        return is_string($host) ? $host.($port !== null ? ":{$port}" : '') : 'прокси';
    }

    /** Адрес, через который прошёл последний удачный запрос. */
    public function working(?string $setting = null): ?string
    {
        $hash = Cache::get(self::LAST_GOOD);

        foreach ($this->all($setting) as $proxy) {
            if (md5($proxy) === $hash) {
                return $proxy;
            }
        }

        return null;
    }

    private function blocked(Response $response): bool
    {
        return $response->status() === 407
            || ($response->status() === 403 && str_contains($response->body(), 'security policy'));
    }

    /**
     * @param  list<string>  $proxies
     * @return list<string> последний рабочий — первым
     */
    private function ordered(array $proxies): array
    {
        $hash = Cache::get(self::LAST_GOOD);
        usort($proxies, fn (string $a, string $b): int => (md5($b) === $hash) <=> (md5($a) === $hash));

        return $proxies;
    }
}
