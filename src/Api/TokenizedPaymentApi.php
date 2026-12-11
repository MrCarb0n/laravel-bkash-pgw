<?php

namespace Tiash\LaravelBkash\Api;

use Tiash\LaravelBkash\Auth\TokenManager;
use Tiash\LaravelBkash\Contracts\BkashClientInterface;
use Tiash\LaravelBkash\Api\Concerns\SendsAuthenticatedRequests;
use Tiash\LaravelBkash\Support\Amount;
use Tiash\LaravelBkash\Support\IdempotencyLock;

/**
 * v2 Tokenized Checkout endpoints under {host}/v2/tokenized-checkout.
 * Note the v2 casing: JSON uses paymentId/trxId (callbacks still use paymentID).
 *
 * @see https://developer.bka.sh/docs/create-payment-3
 */
class TokenizedPaymentApi
{
    use SendsAuthenticatedRequests;

    /**
     * @deprecated v2 has no mode field; kept for BC with existing references.
     */
    public const MODE_CHECKOUT = '0011';
    /**
     * @deprecated v2 has no mode field; kept for BC with existing references.
     */
    public const MODE_AGREEMENT_PAYMENT = '0001';

    private $client;
    private $tokenManager;
    private $idempotency;
    private $baseUrl;
    private $callbackUrl;

    public function __construct(
        BkashClientInterface $client,
        TokenManager $tokenManager,
        IdempotencyLock $idempotency,
        string $baseUrl,
        string $callbackUrl,
    ) {
        $this->client       = $client;
        $this->tokenManager = $tokenManager;
        $this->idempotency  = $idempotency;
        $this->baseUrl      = rtrim($baseUrl, '/');
        $this->callbackUrl  = $callbackUrl;
    }

    /**
     * Create a tokenized payment; redirect the payer to the returned bkashURL.
     * Pass agreementId/agreementID to charge against a saved agreement instead.
     */
    public function create(array $data, string $account = 'default'): array
    {
        $agreementId = $data['agreementId'] ?? $data['agreementID'] ?? null;

        $payload = [
            'callbackURL'           => $data['callbackURL'] ?? $this->callbackUrl,
            'amount'                => Amount::format($data['amount'] ?? 0),
            'currency'              => $data['currency'] ?? 'BDT',
            'intent'                => $data['intent'] ?? 'sale',
            'merchantInvoiceNumber' => $data['merchantInvoiceNumber'] ?? '',
        ];

        if ($agreementId !== null && $agreementId !== '') {
            $payload = ['agreementId' => $agreementId] + $payload;
            $endpoint = '/payment-with-agreement/create';
        } else {
            $payload = ['payerReference' => $data['payerReference'] ?? ''] + $payload;
            $endpoint = '/payment/create';
        }

        if (!empty($data['payerReference']) && $agreementId) {
            $payload['payerReference'] = $data['payerReference'];
        }

        if (!empty($data['subMerchantName'])) {
            $payload['subMerchantName'] = $data['subMerchantName'];
        }

        if (!empty($data['merchantAssociationInfo'])) {
            $payload['merchantAssociationInfo'] = $data['merchantAssociationInfo'];
        }

        return $this->postAuthenticated($this->baseUrl . $endpoint, $payload, $account);
    }

    /**
     * Finalize a payment. Guarded: bKash allows exactly one execution attempt per paymentId.
     */
    public function execute(string $paymentId, string $account = 'default'): array
    {
        return $this->idempotency->executeOnce(
            "execute_{$paymentId}",
            fn () => $this->postAuthenticated(
                $this->baseUrl . '/payment/execute',
                ['paymentId' => $paymentId],
                $account,
            ),
        );
    }

    /**
     * Finalize a payment created against an agreement (same one-attempt guard as execute()).
     */
    public function executeWithAgreement(string $paymentId, string $agreementId, string $account = 'default'): array
    {
        return $this->idempotency->executeOnce(
            "execute_{$paymentId}",
            fn () => $this->postAuthenticated(
                $this->baseUrl . '/payment-with-agreement/execute',
                ['paymentId' => $paymentId, 'agreementId' => $agreementId],
                $account,
            ),
        );
    }

    /**
     * Get current status of an initiated/executed payment by paymentId.
     */
    public function query(string $paymentId, string $account = 'default'): array
    {
        return $this->postAuthenticated(
            $this->baseUrl . '/query/payment',
            ['paymentId' => $paymentId],
            $account,
        );
    }

    /**
     * Look up a completed transaction by its bKash trxId.
     */
    public function search(string $trxId, string $account = 'default'): array
    {
        return $this->postAuthenticated(
            $this->baseUrl . '/general/search-transaction',
            ['trxId' => $trxId],
            $account,
        );
    }

}
