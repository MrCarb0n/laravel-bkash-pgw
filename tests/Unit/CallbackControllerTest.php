<?php

namespace Tiash\LaravelBkash\Tests\Unit;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request as HttpRequest;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request;
use Tiash\LaravelBkash\Api\AgreementApi;
use Tiash\LaravelBkash\Api\TokenizedPaymentApi;
use Tiash\LaravelBkash\Auth\Credentials;
use Tiash\LaravelBkash\Auth\TokenCache;
use Tiash\LaravelBkash\Auth\TokenManager;
use Tiash\LaravelBkash\Events\AgreementCompleted;
use Tiash\LaravelBkash\Events\PaymentCompleted;
use Tiash\LaravelBkash\Http\Controllers\CallbackController;
use Tiash\LaravelBkash\Http\GuzzleClient;
use Tiash\LaravelBkash\Http\ResponseNormalizer;
use Tiash\LaravelBkash\Support\IdempotencyLock;
use Tiash\LaravelBkash\Tests\TestCase;

class CallbackControllerTest extends TestCase
{
    private const V2_BASE = 'https://tokenized.sandbox.bka.sh/v2/tokenized-checkout';

    public function test_replayed_callback_fires_payment_completed_once(): void
    {
        $paid = ['paymentId' => 'PAY1', 'transactionStatus' => 'Completed', 'trxId' => 'TRX1'];
        [$controller] = $this->makeController(new MockHandler([
            new Response(200, [], json_encode($paid)),
            new Response(200, [], json_encode($paid)),
        ]));
        $events = &$this->collect(PaymentCompleted::class);

        $request = Request::create('/bkash/callback?status=success&paymentID=PAY1');
        $controller->handle($request);
        $controller->handle($request);

        $this->assertCount(1, $events);
    }

    public function test_execute_timeout_falls_back_to_query_and_fires_once(): void
    {
        $paid = ['paymentId' => 'PAY1', 'transactionStatus' => 'Completed', 'trxId' => 'TRX1'];
        [$controller, $handler] = $this->makeController(new MockHandler([
            new ConnectException('Simulated timeout', new HttpRequest('POST', self::V2_BASE . '/payment/execute')),
            new Response(200, [], json_encode($paid)),
        ]));
        $events = &$this->collect(PaymentCompleted::class);

        $controller->handle(Request::create('/bkash/callback?status=success&paymentID=PAY1'));

        $this->assertCount(1, $events);
        $this->assertStringEndsWith('/query/payment', $handler->getLastRequest()->getUri()->getPath());
    }

    public function test_agreement_callback_fires_agreement_completed_not_payment(): void
    {
        $executed = ['agreementId' => 'AGR1', 'agreementStatus' => 'Completed', 'payerAccount' => '01700000000'];
        [$controller] = $this->makeController(new MockHandler([
            new Response(200, [], json_encode($executed)),
            new Response(200, [], json_encode($executed)),
        ]));
        $agreements = &$this->collect(AgreementCompleted::class);
        $payments = &$this->collect(PaymentCompleted::class);

        $request = Request::create('/bkash/callback?status=success&agreementId=AGR1');
        $controller->handle($request);
        $controller->handle($request);

        $this->assertCount(1, $agreements);
        $this->assertCount(0, $payments);
    }

    public function test_payment_with_agreement_callback_uses_agreement_execute(): void
    {
        $paid = ['paymentId' => 'PAY9', 'trxId' => 'TRX9', 'transactionStatus' => 'Completed', 'agreementId' => 'AGR9'];
        [$controller, $handler] = $this->makeController(new MockHandler([
            new Response(200, [], json_encode($paid)),
        ]));
        $events = &$this->collect(PaymentCompleted::class);

        $controller->handle(Request::create('/bkash/callback?status=success&paymentID=PAY9&agreementId=AGR9'));

        $this->assertCount(1, $events);
        $last = $handler->getLastRequest();
        $this->assertStringEndsWith('/payment-with-agreement/execute', $last->getUri()->getPath());
        $this->assertSame(['paymentId' => 'PAY9', 'agreementId' => 'AGR9'], json_decode((string) $last->getBody(), true));
    }

    public function test_listener_failure_releases_dedup_so_replay_fires_event(): void
    {
        $paid = ['paymentId' => 'PAY1', 'transactionStatus' => 'Completed', 'trxId' => 'TRX1'];
        [$controller] = $this->makeController(new MockHandler([
            new Response(200, [], json_encode($paid)),
            new Response(200, [], json_encode($paid)),
        ]));

        $this->app['events']->listen(PaymentCompleted::class, function () {
            throw new \RuntimeException('listener outage');
        });

        $request = Request::create('/bkash/callback?status=success&paymentID=PAY1');

        try {
            $controller->handle($request);
            $this->fail('Expected listener exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('listener outage', $e->getMessage());
        }

        $this->app['events']->forget(PaymentCompleted::class);
        $events = &$this->collect(PaymentCompleted::class);

        $controller->handle($request);

        $this->assertCount(1, $events);
    }

    public function test_agreement_execute_timeout_falls_back_to_status_query(): void
    {
        [$controller, $handler] = $this->makeController(new MockHandler([
            new ConnectException('Simulated timeout', new HttpRequest('POST', self::V2_BASE . '/agreement/execute')),
            new Response(200, [], json_encode(['agreementId' => 'AGR1', 'agreementStatus' => 'Completed'])),
        ]));
        $agreements = &$this->collect(AgreementCompleted::class);

        $controller->handle(Request::create('/bkash/callback?status=success&agreementId=AGR1'));

        $this->assertCount(1, $agreements);
        $this->assertStringEndsWith('/query/agreement', $handler->getLastRequest()->getUri()->getPath());
    }

    private function makeController(MockHandler $handler): array
    {
        $store = $this->app['cache']->store('array');

        $client = new GuzzleClient(
            self::V2_BASE,
            ['timeout' => 30, 'connect_timeout' => 10, 'retry' => 0],
            new ResponseNormalizer(),
            HandlerStack::create($handler),
        );

        $credentials = new Credentials(config('bkash.accounts'));
        $tokens = new TokenManager($client, new TokenCache($store), $credentials, self::V2_BASE);
        $lock = new IdempotencyLock($store);

        $payments = new TokenizedPaymentApi($client, $tokens, $lock, self::V2_BASE, 'https://example.com/bkash/callback');
        $agreements = new AgreementApi($client, $tokens, self::V2_BASE, 'https://example.com/bkash/callback');

        (new TokenCache($store))->put('default', ['id_token' => 'cached_token', 'expires_in' => 3600]);

        return [new CallbackController($payments, $agreements, $lock), $handler];
    }

    private function &collect(string $eventClass): array
    {
        $events = [];
        $this->app['events']->listen($eventClass, function ($event) use (&$events) {
            $events[] = $event;
        });

        return $events;
    }
}
