<?php

namespace Tiash\LaravelBkash\Tests\Unit;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Tiash\LaravelBkash\Auth\Credentials;
use Tiash\LaravelBkash\Auth\TokenCache;
use Tiash\LaravelBkash\Auth\TokenManager;
use Tiash\LaravelBkash\Http\GuzzleClient;
use Tiash\LaravelBkash\Http\ResponseNormalizer;
use Tiash\LaravelBkash\Tests\TestCase;

class TokenManagerTest extends TestCase
{
    private const V2_BASE = 'https://tokenized.sandbox.bka.sh/v2/tokenized-checkout';

    public function test_get_token_refreshes_when_only_refresh_token_cached(): void
    {
        $this->primeRefreshOnly('r1');
        $history = [];
        $handler = new MockHandler([
            new Response(200, [], json_encode(['id_token' => 'fresh', 'refresh_token' => 'r2', 'expires_in' => 3600])),
        ]);
        $manager = $this->makeManager($handler, $history);

        $this->assertSame('fresh', $manager->getToken());
        $this->assertStringEndsWith('/auth/refresh-token', $history[0]['request']->getUri()->getPath());
        $this->assertSame('r1', json_decode((string) $history[0]['request']->getBody(), true)['refresh_token']);
    }

    public function test_get_token_grants_when_nothing_cached(): void
    {
        $history = [];
        $handler = new MockHandler([
            new Response(200, [], json_encode(['id_token' => 'granted', 'refresh_token' => 'r1', 'expires_in' => 3600])),
        ]);
        $manager = $this->makeManager($handler, $history);

        $this->assertSame('granted', $manager->getToken());
        $this->assertStringEndsWith('/auth/grant-token', $history[0]['request']->getUri()->getPath());
    }

    public function test_grant_uses_configured_checkout_family_path(): void
    {
        $history = [];
        $handler = new MockHandler([
            new Response(200, [], json_encode(['id_token' => 'ck-token', 'refresh_token' => 'r1', 'expires_in' => 3600])),
        ]);
        $stack = \GuzzleHttp\HandlerStack::create($handler);
        $stack->push(Middleware::history($history));
        $client = new GuzzleClient(
            'https://checkout.sandbox.bka.sh/v1.2.0-beta/checkout',
            ['timeout' => 30, 'connect_timeout' => 10, 'retry' => 0],
            new ResponseNormalizer(),
            $stack,
        );
        $manager = new TokenManager(
            $client,
            new TokenCache($this->app['cache']->store('array'), 300, 'checkout-sandbox'),
            new Credentials(config('bkash.accounts')),
            'https://checkout.sandbox.bka.sh/v1.2.0-beta/checkout',
            '/token/grant',
            '/token/refresh',
        );

        $this->assertSame('ck-token', $manager->getToken());
        $this->assertStringEndsWith('/checkout/token/grant', $history[0]['request']->getUri()->getPath());
    }

    public function test_refresh_failure_falls_back_to_grant(): void
    {
        $this->primeRefreshOnly('stale');
        $history = [];
        $handler = new MockHandler([
            new Response(401, [], json_encode(['externalCode' => '2079', 'errorMessageEn' => 'Invalid app Token'])),
            new Response(200, [], json_encode(['id_token' => 'granted', 'refresh_token' => 'r9', 'expires_in' => 3600])),
        ]);
        $manager = $this->makeManager($handler, $history);

        $this->assertSame('granted', $manager->getToken());
        $this->assertCount(2, $history);
        $this->assertStringEndsWith('/auth/grant-token', $history[1]['request']->getUri()->getPath());
    }

    private function makeManager(MockHandler $handler, array &$history): TokenManager
    {
        $stack = HandlerStack::create($handler);
        $stack->push(Middleware::history($history));

        $client = new GuzzleClient(
            self::V2_BASE,
            ['timeout' => 30, 'connect_timeout' => 10, 'retry' => 0],
            new ResponseNormalizer(),
            $stack,
        );

        return new TokenManager(
            $client,
            new TokenCache($this->app['cache']->store('array')),
            new Credentials(config('bkash.accounts')),
            self::V2_BASE,
        );
    }

    private function primeRefreshOnly(string $refreshToken): void
    {
        $cache = new TokenCache($this->app['cache']->store('array'));
        $cache->put('default', ['id_token' => 'expired', 'refresh_token' => $refreshToken, 'expires_in' => 3600]);
        $cache->forget('default');
    }
}
