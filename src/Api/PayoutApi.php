<?php

namespace Tiash\LaravelBkash\Api;

use Tiash\LaravelBkash\Auth\TokenManager;
use Tiash\LaravelBkash\Contracts\BkashClientInterface;
use Tiash\LaravelBkash\Api\Concerns\SendsAuthenticatedRequests;
use Tiash\LaravelBkash\Exceptions\ApiException;
use Tiash\LaravelBkash\Support\Amount;

class PayoutApi
{
    use SendsAuthenticatedRequests;

    private $client;
    private $tokenManager;
    private $baseUrl;
    private $checkoutBase;
    private $checkoutTokenManager;

    public function __construct(
        BkashClientInterface $client,
        TokenManager $tokenManager,
        string $baseUrl,
        string $checkoutBase,
        ?TokenManager $checkoutTokenManager = null,
    ) {
        $this->client       = $client;
        $this->tokenManager = $tokenManager;
        $this->baseUrl      = rtrim($baseUrl, '/');
        $this->checkoutBase = rtrim($checkoutBase, '/');
        $this->checkoutTokenManager = $checkoutTokenManager;
    }

    /**
     * Send funds real-time to a beneficiary wallet (B2C).
     * POST {checkout-host}/{version}/checkout/payment/b2cPayment
     * Authenticates with the Checkout-API token manager when configured
     * (the checkout host rejects tokenized-host credentials — sandbox-verified).
     */
    public function disburse(string $receiver, $amount, string $reference, string $currency = 'BDT', string $account = 'default'): array
    {
        $payload = [
            'receiverMSISDN'        => $receiver,
            'amount'                => Amount::format($amount),
            'currency'              => $currency,
            'merchantInvoiceNumber' => $reference,
        ];

        return $this->postAuthenticated(
            $this->checkoutBase . '/checkout/payment/b2cPayment',
            $payload,
            $account,
            $this->checkoutTokenManager,
        );
    }

    /** Send funds to another business wallet (B2B). Requires payoutID from bKash.
     *  POST {host}/{version}/tokenized/payout/b2b */
    public function disburseB2B(string $payoutId, string $receiver, $amount, string $reference, string $currency = 'BDT', string $account = 'default'): array
    {
        $payload = [
            'payoutID'              => $payoutId,
            'receiverMSISDN'        => $receiver,
            'amount'                => Amount::format($amount),
            'currency'              => $currency,
            'merchantInvoiceNumber' => $reference,
        ];

        return $this->postAuthenticated(
            $this->baseUrl . '/payout/b2b',
            $payload,
            $account,
        );
    }

    /** Initiate a B2B payout — returns payoutID required for disburseB2B.
     *  POST {host}/{version}/tokenized/payout/initiate */
    public function initiateB2B(string $type = 'B2B', string $reference = '', string $account = 'default'): array
    {
        $payload = [
            'type' => $type,
        ];
        if ($reference !== '') {
            $payload['reference'] = $reference;
        }

        return $this->postAuthenticated(
            $this->baseUrl . '/payout/initiate',
            $payload,
            $account,
        );
    }

    /**
     * Query status of a B2B payout by payoutID.
     * GET with the payoutID appended to the path, as in bKash's official
     * tokenized-checkout demo JS (queryPaymentB2bResponse).
     * Verified live against the bKash sandbox on 2026-12-12.
     */
    public function queryB2B(string $payoutId, string $account = 'default'): array
    {
        return $this->getAuthenticated(
            $this->baseUrl . '/payout/query/' . $payoutId,
            $account,
        );
    }

    /**
     * Full B2B payout workflow: initiate -> disburse in one call.
     */
    public function disburseB2BWorkflow(
        string $receiver,
        $amount,
        string $reference,
        string $currency = 'BDT',
        string $type = 'B2B',
        string $initReference = '',
        string $account = 'default',
    ): array {
        $initiate = $this->initiateB2B($type, $initReference, $account);

        if (!isset($initiate['payoutID'])) {
            throw new \RuntimeException('Failed to initiate B2B payout: ' . ($initiate['statusMessage'] ?? $initiate['errorMessageEn'] ?? 'Unknown error'));
        }

        $payoutId = $initiate['payoutID'];

        try {
            return $this->disburseB2B($payoutId, $receiver, $amount, $reference, $currency, $account);
        } catch (ApiException $e) {
            // Business rejection: keep the documented type/code/raw response,
            // adding the payoutID so callers can query before deciding to retry.
            throw new ApiException(
                "B2B payout [{$payoutId}] was initiated but disbursement was rejected: {$e->getMessage()} "
                . "Call queryB2B('{$payoutId}') before retrying.",
                $e->getErrorCode(),
                $e->getRawResponse(),
            );
        } catch (\Throwable $e) {
            // Keep the payoutID reachable: callers must queryB2B() before retrying.
            throw new \Tiash\LaravelBkash\Exceptions\NetworkException(
                "B2B payout [{$payoutId}] was initiated but disbursement failed: {$e->getMessage()} "
                . "Call queryB2B('{$payoutId}') before retrying.",
                0,
                $e,
            );
        }
    }

}
