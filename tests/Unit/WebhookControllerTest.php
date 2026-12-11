<?php

namespace Tiash\LaravelBkash\Tests\Unit;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Http\Request;
use Tiash\LaravelBkash\Events\PaymentCompleted;
use Tiash\LaravelBkash\Http\Controllers\WebhookController;
use Tiash\LaravelBkash\Security\SnsCertificateStore;
use Tiash\LaravelBkash\Security\SnsSignatureVerifier;
use Tiash\LaravelBkash\Tests\TestCase;

class WebhookControllerTest extends TestCase
{
    public function test_listener_failure_releases_claim_so_redelivery_succeeds(): void
    {
        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        $publicKey = openssl_pkey_get_details($key)['key'];

        $certStore = $this->createMock(SnsCertificateStore::class);
        $certStore->method('get')->willReturn($publicKey);

        $cache = new Repository(new ArrayStore());
        $verifier = new SnsSignatureVerifier($certStore, $cache);
        $controller = new WebhookController($verifier);

        $payload = [
            'Type'             => 'Notification',
            'MessageId'        => 'msg-redelivery',
            'TopicArn'         => 'arn:aws:sns:ap-southeast-1:123:bpt',
            'Message'          => json_encode(['trxID' => 'TRX1', 'transactionStatus' => 'Completed', 'amount' => '100.00']),
            'Timestamp'        => '2026-08-24T12:00:00.000Z',
            'SignatureVersion' => '1',
            'SigningCertURL'   => 'https://sns.ap-southeast-1.amazonaws.com/SimpleNotificationService-test.pem',
        ];

        $string = '';
        foreach (['Message', 'MessageId', 'Timestamp', 'TopicArn', 'Type'] as $field) {
            $string .= $field . "\n" . $payload[$field] . "\n";
        }
        openssl_sign($string, $signature, $key, OPENSSL_ALGO_SHA1);
        $payload['Signature'] = base64_encode($signature);
        $body = json_encode($payload);

        $makeRequest = fn () => Request::create('/bkash/webhook', 'POST', [], [], [], ['CONTENT_TYPE' => 'text/plain'], $body);

        $attempts = 0;
        $this->app['events']->listen(PaymentCompleted::class, function () use (&$attempts) {
            $attempts++;

            throw new \RuntimeException('Simulated listener outage');
        });

        try {
            $controller->handle($makeRequest());
            $this->fail('Expected listener exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated listener outage', $e->getMessage());
        }

        // Redelivery after the failure must be processed, not rejected as duplicate.
        $this->app['events']->forget(PaymentCompleted::class);
        $handled = 0;
        $this->app['events']->listen(PaymentCompleted::class, function () use (&$handled) {
            $handled++;
        });

        $response = $controller->handle($makeRequest());
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, $handled);

        // A third delivery of the completed message is a duplicate.
        $duplicate = $controller->handle($makeRequest());
        $this->assertSame(400, $duplicate->getStatusCode());
        $this->assertSame(1, $attempts);
    }

    public function test_failed_subscription_fetch_releases_claim_for_redelivery(): void
    {
        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        $publicKey = openssl_pkey_get_details($key)['key'];

        $certStore = $this->createMock(SnsCertificateStore::class);
        $certStore->method('get')->willReturn($publicKey);

        $verifier = new SnsSignatureVerifier($certStore, new Repository(new ArrayStore()));

        $controller = new class ($verifier) extends WebhookController {
            public bool $confirmResult = false;

            protected function confirmSubscription(string $subscribeUrl): bool
            {
                return $this->confirmResult;
            }
        };

        $payload = [
            'Type'             => 'SubscriptionConfirmation',
            'MessageId'        => 'sub-1',
            'TopicArn'         => 'arn:aws:sns:ap-southeast-1:123:bpt',
            'Message'          => 'You have chosen to subscribe',
            'SubscribeURL'     => 'https://sns.ap-southeast-1.amazonaws.com/?Action=ConfirmSubscription',
            'Token'            => 'token-1',
            'Timestamp'        => '2026-08-24T12:00:00.000Z',
            'SignatureVersion' => '1',
            'SigningCertURL'   => 'https://sns.ap-southeast-1.amazonaws.com/SimpleNotificationService-test.pem',
        ];

        $string = '';
        foreach (['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'] as $field) {
            $string .= $field . "\n" . $payload[$field] . "\n";
        }
        openssl_sign($string, $signature, $key, OPENSSL_ALGO_SHA1);
        $payload['Signature'] = base64_encode($signature);
        $body = json_encode($payload);

        $makeRequest = fn () => Request::create('/bkash/webhook', 'POST', [], [], [], ['CONTENT_TYPE' => 'text/plain'], $body);

        $this->assertSame(500, $controller->handle($makeRequest())->getStatusCode());

        $controller->confirmResult = true;

        $this->assertSame(200, $controller->handle($makeRequest())->getStatusCode());
        $this->assertSame(400, $controller->handle($makeRequest())->getStatusCode());
    }

    public function test_unexpected_verification_error_does_not_leak_message(): void
    {
        $verifier = $this->createMock(SnsSignatureVerifier::class);
        $verifier->method('verify')->willThrowException(new \RuntimeException('secret db detail'));

        $controller = new WebhookController($verifier);
        $request = Request::create('/bkash/webhook', 'POST', [], [], [], ['CONTENT_TYPE' => 'text/plain'], '{}');

        $response = $controller->handle($request);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Invalid webhook', $response->getContent());
    }
}
