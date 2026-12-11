<?php

namespace Tiash\LaravelBkash\Security;

use Tiash\LaravelBkash\Exceptions\SignatureException;

/**
 * Verifies AWS SNS message signatures used by bKash webhooks.
 * Deduplication is two-phase: claim() before handling, complete() after
 * successful handling, release() to allow redelivery after a failure.
 *
 * @see https://docs.aws.amazon.com/sns/latest/dg/sns-verify-signature-of-message.html
 */
class SnsSignatureVerifier
{
    private $certStore;
    private $cache;
    private $dedupTtl;
    private $expectedTopicArn;

    public function __construct(SnsCertificateStore $certStore, $cache, int $dedupTtl = 86400, ?string $expectedTopicArn = null)
    {
        $this->certStore        = $certStore;
        $this->cache            = $cache;
        $this->dedupTtl         = $dedupTtl;
        $this->expectedTopicArn = $expectedTopicArn;
    }

    /**
     * Verify an inbound SNS request body (signature and topic only; no dedup).
     * Returns ['type' => ..., 'message_id' => ...] plus payload data.
     *
     * @throws SignatureException
     */
    public function verify(string $body): array
    {
        $payload = json_decode($body, true);

        if (!is_array($payload)) {
            throw new SignatureException('Invalid JSON payload');
        }

        $this->verifySignature($payload);

        $messageId = (string) ($payload['MessageId'] ?? '');

        if (($payload['Type'] ?? '') === 'SubscriptionConfirmation') {
            return [
                'type'         => 'subscription_confirmation',
                'message_id'   => $messageId,
                'subscribe_url' => $payload['SubscribeURL'] ?? '',
            ];
        }

        if (($payload['Type'] ?? '') === 'Notification') {
            $message = $payload['Message'] ?? '';
            $message = is_array($message) ? $message : json_decode((string) $message, true);

            if (!is_array($message)) {
                throw new SignatureException('Invalid Notification Message');
            }

            return ['type' => 'notification', 'message_id' => $messageId, 'data' => $message];
        }

        throw new SignatureException('Unknown SNS message type');
    }

    /**
     * Atomically claim a MessageId for processing. False = duplicate.
     */
    public function claim(string $messageId): bool
    {
        if ($messageId === '') {
            return true;
        }

        if (!$this->cache->add($this->processingKey($messageId), true, 3600)) {
            return false;
        }

        if ($this->cache->has($this->doneKey($messageId))) {
            $this->release($messageId);

            return false;
        }

        return true;
    }

    /**
     * Mark a claimed MessageId fully processed (suppresses redelivery).
     */
    public function complete(string $messageId): void
    {
        if ($messageId === '') {
            return;
        }

        $this->cache->put($this->doneKey($messageId), true, $this->dedupTtl);
        $this->cache->forget($this->processingKey($messageId));
    }

    /**
     * Release a claim without completing, so SNS redelivery can retry.
     */
    public function release(string $messageId): void
    {
        if ($messageId !== '') {
            $this->cache->forget($this->processingKey($messageId));
        }
    }

    private function processingKey(string $messageId): string
    {
        return "bkash_sns_processing_{$messageId}";
    }

    private function doneKey(string $messageId): string
    {
        return "bkash_sns_dedup_{$messageId}";
    }

    private function verifySignature(array $payload): void
    {
        $required = ['Signature', 'SigningCertURL', 'MessageId', 'Type', 'Timestamp', 'TopicArn', 'Message'];
        if (in_array($payload['Type'] ?? '', ['SubscriptionConfirmation', 'UnsubscribeConfirmation'], true)) {
            $required[] = 'SubscribeURL';
            $required[] = 'Token';
        }

        foreach ($required as $field) {
            $value = $payload[$field] ?? null;
            // Message may arrive as a JSON object (see bKash IPN samples) instead of a string.
            $valid = $field === 'Message'
                ? (is_scalar($value) || is_array($value)) && $value !== '' && $value !== []
                : is_scalar($value) && $value !== '';
            if (!$valid) {
                throw new SignatureException("Missing {$field} in SNS message");
            }
        }

        if (!empty($this->expectedTopicArn) && $payload['TopicArn'] !== $this->expectedTopicArn) {
            throw new SignatureException('Unexpected TopicArn');
        }

        if (!$this->isTrustedCertUrl((string) $payload['SigningCertURL'])) {
            throw new SignatureException('Untrusted SigningCertURL host');
        }

        $publicKey = openssl_pkey_get_public($this->certStore->get($payload['SigningCertURL']));

        if ($publicKey === false) {
            throw new SignatureException('Invalid SNS signing certificate');
        }

        $version = (string) ($payload['SignatureVersion'] ?? '1');
        $algorithm = match ($version) {
            '1' => OPENSSL_ALGO_SHA1,
            '2' => OPENSSL_ALGO_SHA256,
            default => throw new SignatureException("Unsupported SignatureVersion: {$version}"),
        };

        $verified = openssl_verify(
            $this->buildStringToSign($payload),
            base64_decode((string) $payload['Signature'], true) ?: '',
            $publicKey,
            $algorithm,
        );

        // openssl_verify returns 1 on success, 0 on failure, -1 on error
        if ($verified === -1) {
            $error = openssl_error_string();

            throw new SignatureException('OpenSSL error during signature verification: ' . ($error ?: 'unknown'));
        }

        if ($verified !== 1) {
            throw new SignatureException('SNS signature verification failed');
        }
    }

    /**
     * Genuine SNS certificates live at sns.<region>.amazonaws.com/SimpleNotificationService-*.pem
     */
    private function isTrustedCertUrl(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);
        $path = (string) parse_url($url, PHP_URL_PATH);

        return str_starts_with($url, 'https://')
            && is_string($host)
            && (bool) preg_match('/^sns\.[a-z0-9-]+\.amazonaws\.com$/', $host)
            && str_starts_with($path, '/SimpleNotificationService-')
            && str_ends_with($path, '.pem');
    }

    private function buildStringToSign(array $payload): string
    {
        $type = $payload['Type'] ?? '';

        if (in_array($type, ['SubscriptionConfirmation', 'UnsubscribeConfirmation'], true)) {
            $fields = ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'];
        } else {
            $fields = ['Message', 'MessageId'];
            if (isset($payload['Subject'])) {
                $fields[] = 'Subject';
            }
            $fields[] = 'Timestamp';
            $fields[] = 'TopicArn';
            $fields[] = 'Type';
        }

        $signable = '';
        foreach ($fields as $field) {
            $value = $payload[$field] ?? '';
            $signable .= $field . "\n" . (is_array($value) ? json_encode($value) : (string) $value) . "\n";
        }

        return $signable;
    }
}
