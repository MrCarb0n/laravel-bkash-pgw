<?php

namespace Tiash\LaravelBkash\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Tiash\LaravelBkash\Events\PaymentCompleted;
use Tiash\LaravelBkash\Events\PaymentFailed;
use Tiash\LaravelBkash\Events\RefundCompleted;
use Tiash\LaravelBkash\Events\WebhookReceived;
use Tiash\LaravelBkash\Security\SnsSignatureVerifier;
use Tiash\LaravelBkash\Exceptions\SignatureException;
use Throwable;

class WebhookController extends Controller
{
    private $verifier;

    public function __construct(SnsSignatureVerifier $verifier)
    {
        $this->verifier = $verifier;
    }

    /**
     * Receive bKash SNS webhook: verify RSA signature, dedup, dispatch domain events.
     */
    public function handle(Request $request)
    {
        try {
            $result = $this->verifier->verify($request->getContent());
        } catch (SignatureException $e) {
            return response('Invalid webhook: ' . $e->getMessage(), 400);
        } catch (Throwable $e) {
            // Never echo internal error text to unauthenticated callers.
            Log::error('bKash webhook verification failed', ['exception' => $e]);

            return response('Invalid webhook', 400);
        }

        $messageId = $result['message_id'] ?? '';

        if (!$this->verifier->claim($messageId)) {
            return response('Invalid webhook: Duplicate MessageId', 400);
        }

        try {
            if ($result['type'] === 'subscription_confirmation') {
                if (!$this->confirmSubscription($result['subscribe_url'])) {
                    // Release + 500 so SNS redelivers and confirmation can retry.
                    $this->verifier->release($messageId);

                    return response('Subscription confirmation failed', 500);
                }

                $this->verifier->complete($messageId);

                return response('Subscribed', 200);
            }

            event(new WebhookReceived($result));

            $data   = $result['data'];
            $status = $data['transactionStatus'] ?? '';

            if ($status === 'Completed') {
                event(new PaymentCompleted($data));
            } elseif (in_array($status, ['Failed', 'Cancelled'], true)) {
                event(new PaymentFailed($data));
            }

            if (($data['transactionType'] ?? '') === 'refund') {
                event(new RefundCompleted($data));
            }
        } catch (Throwable $e) {
            // Listener failure: release the claim so SNS redelivery retries.
            $this->verifier->release($messageId);

            throw $e;
        }

        $this->verifier->complete($messageId);

        return response('OK', 200);
    }

    protected function confirmSubscription(string $subscribeUrl): bool
    {
        $host = parse_url($subscribeUrl, PHP_URL_HOST);

        if (!str_starts_with($subscribeUrl, 'https://')
            || !is_string($host)
            || !(bool) preg_match('/^sns\.[a-z0-9-]+\.amazonaws\.com$/', $host)) {
            return false;
        }

        $context = stream_context_create([
            'http' => [
                'method'          => 'GET',
                'timeout'         => 10,
                'follow_location' => 0,
            ],
        ]);

        return @file_get_contents($subscribeUrl, false, $context) !== false;
    }
}
