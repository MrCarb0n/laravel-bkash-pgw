<?php

namespace Tiash\LaravelBkash\Api;

use Tiash\LaravelBkash\Auth\TokenManager;
use Tiash\LaravelBkash\Contracts\BkashClientInterface;
use Tiash\LaravelBkash\Api\Concerns\SendsAuthenticatedRequests;

/**
 * v2 agreement endpoints under {host}/v2/tokenized-checkout/agreement.
 * In v2 the create response already contains agreementId, and execute/query/cancel take it.
 *
 * @see https://developer.bka.sh/v2/docs/create-agreement-1
 */
class AgreementApi
{
    use SendsAuthenticatedRequests;

    private $client;
    private $tokenManager;
    private $baseUrl;
    private $callbackUrl;

    public function __construct(
        BkashClientInterface $client,
        TokenManager $tokenManager,
        string $baseUrl,
        string $callbackUrl,
    ) {
        $this->client       = $client;
        $this->tokenManager = $tokenManager;
        $this->baseUrl      = rtrim($baseUrl, '/');
        $this->callbackUrl  = $callbackUrl;
    }

    /**
     * Create an agreement (mandate) request; redirect payer to returned bkashURL.
     */
    public function create(array $data, string $account = 'default'): array
    {
        $payload = [
            'payerReference' => $data['payerReference'] ?? '',
            'callbackURL'    => $data['callbackURL'] ?? $this->callbackUrl,
        ];

        return $this->postAuthenticated($this->baseUrl . '/agreement/create', $payload, $account);
    }

    /**
     * Finalize an agreement after payer confirmation, by agreementId from the create response.
     */
    public function execute(string $agreementId, string $account = 'default'): array
    {
        return $this->postAuthenticated(
            $this->baseUrl . '/agreement/execute',
            ['agreementId' => $agreementId],
            $account,
        );
    }

    /**
     * Check the current status of an agreement.
     */
    public function status(string $agreementId, string $account = 'default'): array
    {
        return $this->postAuthenticated(
            $this->baseUrl . '/query/agreement',
            ['agreementId' => $agreementId],
            $account,
        );
    }

    /**
     * Cancel a stored agreement.
     */
    public function cancel(string $agreementId, string $account = 'default'): array
    {
        return $this->postAuthenticated(
            $this->baseUrl . '/agreement/cancel',
            ['agreementId' => $agreementId],
            $account,
        );
    }

}
