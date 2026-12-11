<?php

namespace Tiash\LaravelBkash\Tests\Unit;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Tiash\LaravelBkash\Api\AgreementApi;
use Tiash\LaravelBkash\Api\PayoutApi;
use Tiash\LaravelBkash\Api\RefundApi;
use Tiash\LaravelBkash\Auth\Credentials;
use Tiash\LaravelBkash\Auth\TokenCache;
use Tiash\LaravelBkash\Auth\TokenManager;
use Tiash\LaravelBkash\Http\GuzzleClient;
use Tiash\LaravelBkash\Http\ResponseNormalizer;
use Tiash\LaravelBkash\Tests\TestCase;

/**
 * Request contracts pinned to https://developer.bka.sh
 */
class ApiContractsTest extends TestCase
{
    private $cacheStore;
    private $handler;

    public function test_refund_posts_to_v2_endpoint(): void
    {
        $client = $this->makeClient();
        $api = $this->makeRefundApi($client);
        $this->primeToken();
        $this->handler->append(new Response(200, [], json_encode([
            'originalTrxId'           => 'TRX1',
            'refundTrxId'             => 'R1',
            'refundTransactionStatus' => 'Completed',
        ])));

        $api->refund('PAY1', 'TRX1', 50, 'reason', 'SKU1');

        $last = $this->handler->getLastRequest();
        $this->assertSame('/v2/tokenized-checkout/refund/payment/transaction', $last->getUri()->getPath());

        $body = json_decode((string) $last->getBody(), true);
        $this->assertSame('PAY1', $body['paymentId']);
        $this->assertSame('TRX1', $body['trxId']);
        $this->assertSame('50.00', $body['refundAmount']);
    }

    public function test_refund_status_posts_to_v2_endpoint(): void
    {
        $client = $this->makeClient();
        $api = $this->makeRefundApi($client);
        $this->primeToken();
        $this->handler->append(new Response(200, [], json_encode([
            'originalTrxId'      => 'TRX1',
            'refundTransactions' => [],
        ])));

        $api->status('PAY1', 'TRX1');

        $last = $this->handler->getLastRequest();
        $this->assertSame('/v2/tokenized-checkout/refund/payment/status', $last->getUri()->getPath());

        $body = json_decode((string) $last->getBody(), true);
        $this->assertSame(['paymentId' => 'PAY1', 'trxId' => 'TRX1'], $body);
    }

    public function test_agreement_create_posts_to_v2_endpoint(): void
    {
        $client = $this->makeClient();
        $api = $this->makeAgreementApi($client);
        $this->primeToken();
        $this->handler->append(new Response(200, [], json_encode([
            'statusCode' => '0000',
            'paymentId'  => 'PAY1',
            'agreementId' => 'AGR1',
            'bkashURL'   => 'https://sandbox.payment.bka.sh/redirect?paymentID=PAY1',
        ])));

        $api->create(['payerReference' => '01712345678']);

        $last = $this->handler->getLastRequest();
        $this->assertSame('/v2/tokenized-checkout/agreement/create', $last->getUri()->getPath());

        $body = json_decode((string) $last->getBody(), true);
        $this->assertArrayNotHasKey('mode', $body);
        $this->assertSame('01712345678', $body['payerReference']);
    }

    public function test_agreement_execute_posts_agreement_id_to_v2_endpoint(): void
    {
        $client = $this->makeClient();
        $api = $this->makeAgreementApi($client);
        $this->primeToken();
        $this->handler->append(new Response(200, [], json_encode([
            'statusCode'      => '0000',
            'agreementId'     => 'AGR1',
            'agreementStatus' => 'Completed',
        ])));

        $api->execute('AGR1');

        $last = $this->handler->getLastRequest();
        $this->assertSame('/v2/tokenized-checkout/agreement/execute', $last->getUri()->getPath());
        $body = json_decode((string) $last->getBody(), true);
        $this->assertSame(['agreementId' => 'AGR1'], $body);
    }

    public function test_b2c_posts_to_checkout_host(): void
    {
        $client = $this->makeClient();
        $api = $this->makePayoutApi($client);
        $this->primeToken();
        $this->handler->append(new Response(200, [], json_encode([
            'trxID'             => 'TRX1',
            'transactionStatus' => 'Completed',
        ])));

        $api->disburse('01700000000', 500, 'INV1');

        $last = $this->handler->getLastRequest();
        $this->assertSame('checkout.sandbox.bka.sh', $last->getUri()->getHost());
        $this->assertSame('/v1.2.0-beta/checkout/payment/b2cPayment', $last->getUri()->getPath());
    }

    public function test_b2b_paths_have_no_doubled_tokenized_segment(): void
    {
        $client = $this->makeClient();
        $api = $this->makePayoutApi($client);
        $this->primeToken();

        $this->handler->append(new Response(200, [], json_encode([
            'payoutID' => 'PO1', 'statusCode' => '0000',
        ])));
        $api->initiateB2B();
        $this->assertSame(
            '/v1.2.0-beta/tokenized/payout/initiate',
            $this->handler->getLastRequest()->getUri()->getPath(),
        );

        $this->handler->append(new Response(200, [], json_encode([
            'trxID' => 'TRX1', 'transactionStatus' => 'Completed',
        ])));
        $api->disburseB2B('PO1', '01700000001', 1000, 'INV1');
        $this->assertSame(
            '/v1.2.0-beta/tokenized/payout/b2b',
            $this->handler->getLastRequest()->getUri()->getPath(),
        );

        $this->handler->append(new Response(200, [], json_encode(['transactionStatus' => 'Initiated'])));
        $api->queryB2B('PO1');
        $this->assertSame('GET', $this->handler->getLastRequest()->getMethod());
        $this->assertSame(
            '/v1.2.0-beta/tokenized/payout/query/PO1',
            $this->handler->getLastRequest()->getUri()->getPath(),
        );
        $this->assertSame('', (string) $this->handler->getLastRequest()->getBody());
    }

    public function test_b2c_uses_checkout_token_manager_when_provided(): void
    {
        $client = $this->makeClient();
        $this->primeToken();

        $checkoutCache = new TokenCache($this->cacheStore, 300, 'checkout-sandbox');
        $checkoutCache->put('default', ['id_token' => 'checkout-token', 'expires_in' => 3600]);
        $checkoutTokens = new TokenManager(
            $client,
            $checkoutCache,
            $this->credentials(),
            'https://checkout.sandbox.bka.sh/v1.2.0-beta/checkout',
            '/token/grant',
            '/token/refresh',
        );

        $api = $this->makePayoutApi($client, $checkoutTokens);
        $this->handler->append(new Response(200, [], json_encode([
            'trxID' => 'TRX1', 'transactionStatus' => 'Completed',
        ])));

        $api->disburse('01700000000', 500, 'INV1');

        $this->assertSame('checkout-token', $this->handler->getLastRequest()->getHeaderLine('Authorization'));
    }

    public function test_agreement_status_and_cancel_use_v2_endpoints(): void
    {
        $client = $this->makeClient();
        $api = $this->makeAgreementApi($client);
        $this->primeToken();

        $this->handler->append(new Response(200, [], json_encode([
            'agreementId' => 'AGR1', 'agreementStatus' => 'Active',
        ])));
        $api->status('AGR1');
        $this->assertSame('/v2/tokenized-checkout/query/agreement', $this->handler->getLastRequest()->getUri()->getPath());
        $this->assertSame(['agreementId' => 'AGR1'], json_decode((string) $this->handler->getLastRequest()->getBody(), true));

        $this->handler->append(new Response(200, [], json_encode([
            'agreementId' => 'AGR1', 'agreementStatus' => 'Cancelled',
        ])));
        $api->cancel('AGR1');
        $this->assertSame('/v2/tokenized-checkout/agreement/cancel', $this->handler->getLastRequest()->getUri()->getPath());
        $this->assertSame(['agreementId' => 'AGR1'], json_decode((string) $this->handler->getLastRequest()->getBody(), true));
    }

    public function test_b2b_workflow_preserves_api_exception_code_and_payout_id(): void
    {
        $client = $this->makeClient();
        $api = $this->makePayoutApi($client);
        $this->primeToken();

        $this->handler->append(new Response(200, [], json_encode([
            'payoutID' => 'PO9', 'statusCode' => '0000',
        ])));
        $this->handler->append(new Response(200, [], json_encode([
            'externalCode' => '2023', 'errorMessageEn' => 'Insufficient Balance',
        ])));

        try {
            $api->disburseB2BWorkflow('01700000001', 1000, 'INV1');
            $this->fail('Expected ApiException');
        } catch (\Tiash\LaravelBkash\Exceptions\ApiException $e) {
            $this->assertSame('2023', $e->getErrorCode());
            $this->assertStringContainsString('PO9', $e->getMessage());
            $this->assertStringContainsString('Insufficient Balance', $e->getMessage());
            $this->assertSame('2023', $e->getRawResponse()['externalCode']);
        }
    }

    public function test_b2b_workflow_failure_preserves_payout_id(): void
    {
        $client = $this->makeClient();
        $api = $this->makePayoutApi($client);
        $this->primeToken();

        $this->handler->append(new Response(200, [], json_encode([
            'payoutID' => 'PO9', 'statusCode' => '0000',
        ])));
        $this->handler->append(new \GuzzleHttp\Exception\ConnectException(
            'Simulated timeout',
            new \GuzzleHttp\Psr7\Request('POST', 'https://tokenized.sandbox.bka.sh/v1.2.0-beta/tokenized/payout/b2b'),
        ));

        try {
            $api->disburseB2BWorkflow('01700000001', 1000, 'INV1');
            $this->fail('Expected NetworkException');
        } catch (\Tiash\LaravelBkash\Exceptions\NetworkException $e) {
            $this->assertStringContainsString('PO9', $e->getMessage());
            $this->assertStringContainsString('queryB2B', $e->getMessage());
        }
    }

    public function test_refresh_token_sends_full_credentials(): void
    {
        $client = $this->makeClient();
        $tokens = $this->makeTokenManager($client);
        $this->primeToken();
        $this->handler->append(new Response(200, [], json_encode([
            'id_token'      => 'new_token',
            'refresh_token' => 'refresh_456',
            'expires_in'    => 3600,
        ])));

        $token = $tokens->refreshToken();

        $this->assertSame('new_token', $token);

        $last = $this->handler->getLastRequest();
        $body = json_decode((string) $last->getBody(), true);
        $this->assertSame('test_app_key', $body['app_key']);
        $this->assertSame('test_app_secret', $body['app_secret']);
        $this->assertSame('refresh_123', $body['refresh_token']);
        $this->assertSame('test_username', $last->getHeaderLine('username'));
    }

    private function makeClient(): GuzzleClient
    {
        $this->cacheStore = $this->app['cache']->store('array');
        $this->handler = new MockHandler();

        return new GuzzleClient(
            'https://tokenized.sandbox.bka.sh/v1.2.0-beta/tokenized',
            ['timeout' => 30, 'connect_timeout' => 10, 'retry' => 0],
            new ResponseNormalizer(),
            HandlerStack::create($this->handler),
        );
    }

    private function credentials(): Credentials
    {
        return new Credentials([
            'default' => [
                'app_key'    => 'test_app_key',
                'app_secret' => 'test_app_secret',
                'username'   => 'test_username',
                'password'   => 'test_password',
            ],
        ]);
    }

    private function makeTokenManager(GuzzleClient $client): TokenManager
    {
        return new TokenManager(
            $client,
            new TokenCache($this->cacheStore),
            $this->credentials(),
            'https://tokenized.sandbox.bka.sh/v2/tokenized-checkout',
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

    private function makeRefundApi(GuzzleClient $client): RefundApi
    {
        return new RefundApi($client, $this->makeTokenManager($client), 'https://tokenized.sandbox.bka.sh');
    }

    private function makeAgreementApi(GuzzleClient $client): AgreementApi
    {
        return new AgreementApi(
            $client,
            $this->makeTokenManager($client),
            'https://tokenized.sandbox.bka.sh/v2/tokenized-checkout',
            'https://example.com/bkash/callback',
        );
    }

    private function makePayoutApi(GuzzleClient $client, ?TokenManager $checkoutTokens = null): PayoutApi
    {
        return new PayoutApi(
            $client,
            $this->makeTokenManager($client),
            'https://tokenized.sandbox.bka.sh/v1.2.0-beta/tokenized',
            'https://checkout.sandbox.bka.sh/v1.2.0-beta',
            $checkoutTokens,
        );
    }
}
