<?php

namespace Tiash\LaravelBkash\Tests\Unit;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use PHPUnit\Framework\TestCase;
use Tiash\LaravelBkash\Exceptions\SignatureException;
use Tiash\LaravelBkash\Security\SnsCertificateStore;
use Tiash\LaravelBkash\Security\SnsSignatureVerifier;

class SnsSignatureVerifierTest extends TestCase
{
    private $privateKey;
    private $publicKeyPem;
    private $cache;
    private $certStore;
    private $verifier;

    protected function setUp(): void
    {
        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);

        openssl_pkey_export($key, $this->privateKey);
        $details = openssl_pkey_get_details($key);
        $this->publicKeyPem = $details['key'];

        $this->cache = new Repository(new ArrayStore());

        $this->certStore = $this->createStub(SnsCertificateStore::class);
        // Real SNS serves an X.509 cert; any PEM payload openssl_pkey_get_public parses works here.
        $this->certStore->method('get')->willReturn($this->publicKeyPem);

        $this->verifier = new SnsSignatureVerifier($this->certStore, $this->cache);
    }

    public function test_valid_signed_notification_passes(): void
    {
        $payload = $this->sign($this->notificationPayload());

        $result = $this->verifier->verify(json_encode($payload));

        $this->assertSame('notification', $result['type']);
        $this->assertSame('TRX1', $result['data']['trxID']);
        $this->assertSame($payload['MessageId'], $result['message_id']);
    }

    public function test_valid_signed_subscription_confirmation_passes(): void
    {
        $payload = $this->notificationPayload();
        $payload['Type'] = 'SubscriptionConfirmation';
        $payload['Message'] = 'You have chosen to subscribe';
        $payload['SubscribeURL'] = 'https://sns.ap-southeast-1.amazonaws.com/?Action=ConfirmSubscription&Token=abc';
        $payload['Token'] = 'abc';

        $result = $this->verifier->verify(json_encode($this->sign($payload)));

        $this->assertSame('subscription_confirmation', $result['type']);
        $this->assertSame($payload['SubscribeURL'], $result['subscribe_url']);
    }

    public function test_signature_version_2_sha256_passes(): void
    {
        $payload = $this->notificationPayload();
        $payload['SignatureVersion'] = '2';

        $result = $this->verifier->verify(json_encode($this->sign($payload)));

        $this->assertSame('notification', $result['type']);
    }

    public function test_tampered_message_fails_verification(): void
    {
        $payload = $this->sign($this->notificationPayload());

        $decoded = json_decode($payload['Message'], true);
        $decoded['amount'] = '999999.00';
        $payload['Message'] = json_encode($decoded);

        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('verification failed');

        $this->verifier->verify(json_encode($payload));
    }

    public function test_untrusted_cert_url_is_rejected(): void
    {
        $payload = $this->notificationPayload();
        $payload['Signature'] = 'AAAA';
        $payload['SigningCertURL'] = 'https://evil.example.com/cert.pem';

        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('Untrusted');

        $this->verifier->verify(json_encode($payload));
    }

    public function test_attacker_controlled_s3_cert_host_is_rejected(): void
    {
        $payload = $this->notificationPayload();
        $payload['Signature'] = 'AAAA';
        $payload['SigningCertURL'] = 'https://attacker-bucket.s3.ap-southeast-1.amazonaws.com/key.pem';

        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('Untrusted');

        $this->verifier->verify(json_encode($payload));
    }

    public function test_unexpected_topic_arn_is_rejected(): void
    {
        $verifier = new SnsSignatureVerifier(
            $this->certStore,
            $this->cache,
            86400,
            'arn:aws:sns:ap-southeast-1:123:expected',
        );
        $payload = $this->sign($this->notificationPayload());

        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('Unexpected TopicArn');

        $verifier->verify(json_encode($payload));
    }

    public function test_claim_complete_release_semantics(): void
    {
        $payload = $this->sign($this->notificationPayload());
        $id = $payload['MessageId'];

        $this->assertTrue($this->verifier->claim($id));
        $this->assertFalse($this->verifier->claim($id), 'concurrent duplicate must not claim');

        $this->verifier->release($id);
        $this->assertTrue($this->verifier->claim($id), 'released claim allows redelivery');

        $this->verifier->complete($id);
        $this->assertFalse($this->verifier->claim($id), 'completed message stays deduplicated');
    }

    public function test_object_message_signed_over_compact_json_passes(): void
    {
        $payload = $this->notificationPayload();
        $payload['Message'] = json_decode($payload['Message'], true);

        $result = $this->verifier->verify(json_encode($this->sign($payload)));

        $this->assertSame('notification', $result['type']);
        $this->assertSame('TRX1', $result['data']['trxID']);
    }

    public function test_missing_fields_are_rejected(): void
    {
        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('Missing Signature');

        $this->verifier->verify(json_encode(['Type' => 'Notification']));
    }

    /**
     * AWS canonical string: field name + value lines, type-specific field order.
     */
    private function stringToSign(array $payload): string
    {
        $fields = ($payload['Type'] ?? '') === 'Notification'
            ? ['Message', 'MessageId', 'Timestamp', 'TopicArn', 'Type']
            : ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'];

        if (($payload['Type'] ?? '') === 'Notification' && isset($payload['Subject'])) {
            array_splice($fields, 2, 0, ['Subject']);
        }

        $string = '';
        foreach ($fields as $field) {
            $value = is_array($payload[$field]) ? json_encode($payload[$field]) : $payload[$field];
            $string .= $field . "\n" . $value . "\n";
        }

        return $string;
    }

    private function sign(array $payload): array
    {
        $algorithm = ($payload['SignatureVersion'] ?? '1') === '2' ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1;
        openssl_sign($this->stringToSign($payload), $signature, $this->privateKey, $algorithm);
        $payload['Signature'] = base64_encode($signature);

        return $payload;
    }

    private function notificationPayload(): array
    {
        return [
            'Type'             => 'Notification',
            'MessageId'        => 'msg-' . uniqid(),
            'TopicArn'         => 'arn:aws:sns:ap-southeast-1:123:bpt',
            'Message'          => json_encode([
                'trxID'             => 'TRX1',
                'transactionStatus' => 'Completed',
                'amount'            => '100.00',
            ]),
            'Timestamp'        => '2026-08-24T12:00:00.000Z',
            'SignatureVersion' => '1',
            'SigningCertURL'   => 'https://sns.ap-southeast-1.amazonaws.com/SimpleNotificationService-test.pem',
        ];
    }
}
