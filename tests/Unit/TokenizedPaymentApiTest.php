<?php

namespace Tiash\LaravelBkash\Tests\Unit;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Tiash\LaravelBkash\Api\TokenizedPaymentApi;
use Tiash\LaravelBkash\Auth\Credentials;
use Tiash\LaravelBkash\Auth\TokenCache;
use Tiash\LaravelBkash\Auth\TokenManager;
use Tiash\LaravelBkash\Http\GuzzleClient;
use Tiash\LaravelBkash\Http\ResponseNormalizer;
use Tiash\LaravelBkash\Support\IdempotencyLock;
use Tiash\LaravelBkash\Tests\TestCase;

class TokenizedPaymentApiTest extends TestCase
{
    private $cacheStore;

    public function test_create_formats_amount_and_returns_response(): void
    {
        $handler = new MockHandler([
            new Response(200, [], json_encode([
                'statusCode'    => '0000',
                'paymentId'     => 'PAY123',
                'bkashURL'      => 'https://sandbox.payment.bka.sh/redirect?paymentID=PAY123',
                'amount'        => '100.00',
                'transactionStatus' => 'Initiated',
            ])),
        ]);

        $api = $this->makeApi($handler);
        $this->primeToken();

        $response = $api->create([
            'payerReference'        => 'ORDER123',
            'amount'                => 100,
            'merchantInvoiceNumber' => 'INV123',
        ]);

        $request = json_decode($handler->getLastRequest()->getBody(), true);
        $this->assertSame('100.00', $request['amount']);
        $this->assertArrayNotHasKey('mode', $request);
        $this->assertStringEndsWith('/v2/tokenized-checkout/payment/create', $handler->getLastRequest()->getUri()->getPath());
        $this->assertSame('https://example.com/bkash/callback', $request['callbackURL']);
        $this->assertSame('PAY123', $response['paymentId']);

        $authHeader = $handler->getLastRequest()->getHeaderLine('Authorization');
        $this->assertSame('cached_token', $authHeader);
        $this->assertSame('test_app_key', $handler->getLastRequest()->getHeaderLine('X-App-Key'));
    }

    public function test_execute_is_idempotent_per_payment(): void
    {
        $handler = new MockHandler([
            new Response(200, [], json_encode([
                'statusCode'        => '0000',
                'transactionStatus' => 'Completed',
                'trxID'             => 'TRX123',
            ])),
        ]);

        $api = $this->makeApi($handler);
        $this->primeToken();

        $response = $api->execute('PAY123');
        $this->assertSame('Completed', $response['transactionStatus']);

        $this->expectException(\RuntimeException::class);
        $api->execute('PAY123');
    }

    public function test_query_posts_payment_id(): void
    {
        $handler = new MockHandler([
            new Response(200, [], json_encode([
                'paymentId'         => 'PAY123',
                'transactionStatus' => 'Completed',
            ])),
        ]);

        $api = $this->makeApi($handler);
        $this->primeToken();

        $response = $api->query('PAY123');

        $request = json_decode($handler->getLastRequest()->getBody(), true);
        $this->assertSame(['paymentId' => 'PAY123'], $request);
        $this->assertSame('Completed', $response['transactionStatus']);
    }

    public function test_search_posts_trx_id(): void
    {
        $handler = new MockHandler([
            new Response(200, [], json_encode([
                'trxID'             => 'TRX123',
                'transactionStatus' => 'Completed',
            ])),
        ]);

        $api = $this->makeApi($handler);
        $this->primeToken();

        $response = $api->search('TRX123');

        $request = json_decode($handler->getLastRequest()->getBody(), true);
        $this->assertSame(['trxId' => 'TRX123'], $request);
        $this->assertSame('Completed', $response['transactionStatus']);
    }

    public function test_query_retries_transient_503(): void
    {
        $handler = new MockHandler([
            new Response(503, [], 'unavailable'),
            new Response(503, [], 'unavailable'),
            new Response(200, [], json_encode(['transactionStatus' => 'Completed'])),
        ]);

        $api = $this->makeApi($handler, 2);
        $this->primeToken();

        $this->assertSame('Completed', $api->query('PAY123')['transactionStatus']);
    }

    public function test_execute_is_never_retried(): void
    {
        $handler = new MockHandler([
            new Response(503, [], 'unavailable'),
            new Response(200, [], json_encode(['transactionStatus' => 'Completed'])),
        ]);

        $api = $this->makeApi($handler, 2);
        $this->primeToken();

        $this->expectException(\Tiash\LaravelBkash\Exceptions\NetworkException::class);
        $api->execute('PAY123');
    }

    public function test_query_refreshes_token_once_on_auth_rejection(): void
    {
        $handler = new MockHandler([
            new Response(401, [], json_encode(['externalCode' => '2079', 'errorMessageEn' => 'Invalid app Token'])),
            new Response(200, [], json_encode(['id_token' => 'fresh-token', 'refresh_token' => 'r2', 'expires_in' => 3600])),
            new Response(200, [], json_encode(['transactionStatus' => 'Completed'])),
        ]);

        $api = $this->makeApi($handler);
        $this->primeToken();

        $this->assertSame('Completed', $api->query('PAY123')['transactionStatus']);
        $this->assertStringEndsWith('/query/payment', $handler->getLastRequest()->getUri()->getPath());
        $this->assertSame('fresh-token', $handler->getLastRequest()->getHeaderLine('Authorization'));
    }

    private function makeApi(MockHandler $handler, int $retry = 0): TokenizedPaymentApi
    {
        $this->cacheStore = $this->app['cache']->store('array');

        $client = new GuzzleClient(
            'https://tokenized.sandbox.bka.sh/v2/tokenized-checkout',
            ['timeout' => 30, 'connect_timeout' => 10, 'retry' => $retry, 'retry_delay' => 0],
            new ResponseNormalizer(),
            HandlerStack::create($handler),
        );

        $credentials = new Credentials([
            'default' => [
                'app_key'    => 'test_app_key',
                'app_secret' => 'test_app_secret',
                'username'   => 'test_username',
                'password'   => 'test_password',
            ],
        ]);

        $tokenManager = new TokenManager(
            $client,
            new TokenCache($this->cacheStore),
            $credentials,
            'https://tokenized.sandbox.bka.sh/v2/tokenized-checkout',
        );

        return new TokenizedPaymentApi(
            $client,
            $tokenManager,
            new IdempotencyLock($this->cacheStore),
            'https://tokenized.sandbox.bka.sh/v2/tokenized-checkout',
            'https://example.com/bkash/callback',
        );
    }

    private function primeToken(): void
    {
        (new TokenCache($this->cacheStore))->put('default', [
            'id_token'      => 'cached_token',
            'refresh_token' => 'refresh_123',
            'expires_in'    => 3600,
        ]);
    }
}
