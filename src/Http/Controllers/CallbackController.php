<?php

namespace Tiash\LaravelBkash\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Tiash\LaravelBkash\Api\AgreementApi;
use Tiash\LaravelBkash\Api\TokenizedPaymentApi;
use Tiash\LaravelBkash\Events\AgreementCompleted;
use Tiash\LaravelBkash\Events\PaymentCompleted;
use Tiash\LaravelBkash\Events\PaymentFailed;
use Tiash\LaravelBkash\Support\IdempotencyLock;

class CallbackController extends Controller
{
    private const EVENT_DEDUP_TTL = 7776000; // 90 days

    private $paymentApi;
    private $agreementApi;
    private $idempotency;

    public function __construct(TokenizedPaymentApi $paymentApi, AgreementApi $agreementApi, IdempotencyLock $idempotency)
    {
        $this->paymentApi   = $paymentApi;
        $this->agreementApi = $agreementApi;
        $this->idempotency  = $idempotency;
    }

    /** Handle bKash redirect callback: execute payment/agreement, dispatch events once.
     *  No signature check: the execute API is the verification (server-to-server,
     *  one attempt per paymentId, only completes for a genuinely verified payment). */
    public function handle(Request $request)
    {
        $status      = $request->query('status');
        $paymentId   = $request->query('paymentID') ?? $request->query('paymentId');
        $agreementId = $request->query('agreementId') ?? $request->query('agreementID');
        $account     = $request->query('account', 'default');

        if (!$paymentId && !$agreementId) {
            return $this->failure('Missing paymentID');
        }

        if ($status !== 'success') {
            return $this->failure($status === 'cancel' ? 'Payment cancelled' : 'Payment failed');
        }

        // Agreement-only callback: bKash sends agreementId without paymentID.
        if (!$paymentId) {
            return $this->handleAgreement((string) $agreementId, $account);
        }

        try {
            $response = $agreementId
                ? $this->paymentApi->executeWithAgreement($paymentId, $agreementId, $account)
                : $this->paymentApi->execute($paymentId, $account);
        } catch (\Throwable $e) {
            // Execute may have timed out after bKash committed the payment.
            // Verify via query before reporting failure — never show "failed"
            // for money that actually moved.
            try {
                $response = $this->paymentApi->query($paymentId, $account);
            } catch (\Throwable) {
                return $this->failure($e->getMessage());
            }

            if (!$this->isCompleted($response)) {
                return $this->failure($e->getMessage());
            }
        }

        if ($this->isCompleted($response)) {
            $trxId = $response['trxId'] ?? $response['trxID'] ?? null;

            // Browser refresh/replay must not re-fire fulfillment listeners.
            $this->fireOnce("payment_callback_{$account}_" . ($trxId ?? $paymentId), new PaymentCompleted($response));

            return $this->success('Payment successful', $trxId);
        }

        $this->fireOnce("payment_failed_callback_{$account}_{$paymentId}", new PaymentFailed($response));

        return $this->failure($response['statusMessage'] ?? $response['errorMessageEn'] ?? 'Payment execution failed');
    }

    private function handleAgreement(string $agreementId, string $account)
    {
        try {
            $response = $this->agreementApi->execute($agreementId, $account);
        } catch (\Throwable $e) {
            // Execute may have timed out after bKash committed the agreement;
            // verify via query before reporting failure (same pattern as payments).
            try {
                $response = $this->agreementApi->status($agreementId, $account);
            } catch (\Throwable) {
                return $this->failure($e->getMessage());
            }

            if (($response['agreementStatus'] ?? '') !== 'Completed') {
                return $this->failure($e->getMessage());
            }
        }

        if (($response['agreementStatus'] ?? '') === 'Completed') {
            $this->fireOnce("agreement_callback_{$account}_{$agreementId}", new AgreementCompleted($response));

            return $this->success('Agreement successful');
        }

        return $this->failure($response['statusMessage'] ?? $response['errorMessageEn'] ?? 'Agreement execution failed');
    }

    private function isCompleted(array $response): bool
    {
        return ($response['transactionStatus'] ?? '') === 'Completed';
    }

    /**
     * Fire $event at most once per dedup key. If a listener throws, the mark
     * is released so a replayed callback can deliver the event again.
     */
    private function fireOnce(string $key, object $event): void
    {
        if (!$this->idempotency->checkAndMark($key, self::EVENT_DEDUP_TTL)) {
            return;
        }

        try {
            event($event);
        } catch (\Throwable $e) {
            $this->idempotency->unmark($key);

            throw $e;
        }
    }

    private function success(string $message, ?string $trxId = null)
    {
        return view('bkash::success', compact('message', 'trxId'));
    }

    private function failure(string $message, ?string $trxId = null)
    {
        return view('bkash::failed', compact('message', 'trxId'));
    }
}
