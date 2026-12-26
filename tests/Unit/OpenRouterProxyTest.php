<?php

namespace Tests\Unit;

use App\Services\Assistant\OpenRouterProxy;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OpenRouterProxyTest extends TestCase
{
    public function test_next_proxy_is_used_and_remembered(): void
    {
        config(['services.openrouter.proxy' => 'http://u:p@10.0.0.1:8888, http://10.0.0.2:8888']);
        $tried = [];
        Http::fake(function ($request, array $options) use (&$tried) {
            $tried[] = $options['proxy'];
            if (str_contains($options['proxy'], '10.0.0.1')) {
                throw new ConnectionException('timeout');
            }

            return Http::response(['ok' => true]);
        });
        $proxies = app(OpenRouterProxy::class);
        $call = fn () => $proxies->send(fn () => Http::acceptJson(), fn ($http) => $http->get('https://openrouter.test/key'));

        $this->assertTrue($call()->successful());
        $this->assertTrue($call()->successful());

        $this->assertSame(['http://u:p@10.0.0.1:8888', 'http://10.0.0.2:8888', 'http://10.0.0.2:8888'], $tried);
        $this->assertSame('10.0.0.2:8888', $proxies->label((string) $proxies->working()));
    }
}
