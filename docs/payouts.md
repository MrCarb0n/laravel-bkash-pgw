# Payouts

Endpoints (legacy families — the current bKash docs index has no payout page, so these paths are carried over from the previous docs):

> Payout endpoints still live in the legacy `{api_version}` families below — the current bKash docs index has no v2 payout successor, so these paths are unchanged in 2.0.

- B2C: `POST {checkout-host}/{version}/checkout/payment/b2cPayment`
- B2B initiate/disburse: `POST {host}/{version}/tokenized/payout/{initiate,b2b}`
- B2B query: `GET {host}/{version}/tokenized/payout/query/{payoutID}` (shape per bKash's official tokenized-checkout JS; verified live against sandbox 2026-12-12 — initiate/query succeed, disbursement reaches receiver validation: `2134` for a personal wallet, `2012` for the merchant's own wallet, so completion needs a second merchant receiver)

The checkout host is configured separately (`checkout_urls`, env `BKASH_CHECKOUT_*_BASE_URL`) because B2C belongs to the Checkout API family, not Tokenized.

## B2C — send money to a wallet

```php
Bkash::payout()->disburse(
    '01700000000',   // receiver MSISDN
    500.00,          // amount
    'INV-12345',     // merchantInvoiceNumber
    'BDT',           // currency (optional)
    'secondary'      // account (optional)
);

// $result['trxID'], $result['transactionStatus'], $result['b2cFee']
```

Requires the B2C product enabled on your merchant account. The checkout host authenticates with **Checkout-API credentials**, not tokenized ones (sandbox-verified: tokenized credentials are rejected at its grant endpoint) — set the optional `checkout_app_key` / `checkout_app_secret` / `checkout_username` / `checkout_password` account fields (env: `BKASH_CHECKOUT_*`) issued for the Checkout API.

## B2B — pay another bKash merchant

The B2B flow has two steps: initiate (returns a `payoutID`), then disburse.

### One call

```php
$result = Bkash::payout()->disburseB2BWorkflow(
    '01700000001',  // receiver merchant MSISDN
    1000.00,
    'INV-12345',
);
```

### Step by step

```php
$initiate = Bkash::payout()->initiateB2B('B2B', 'REF-001');
$payoutId = $initiate['payoutID'];

$disburse = Bkash::payout()->disburseB2B($payoutId, '01700000001', 1000.00, 'INV-12345');

// check later
$status = Bkash::payout()->queryB2B($payoutId);
```

Notes from bKash docs:

- amount must be ≥ 1.00
- `merchantInvoiceNumber`: max 256 chars, no spaces or special characters except `_` and `-`
- On certain error codes you must call `queryB2B()` before retrying — the response tells you if a payout already went through
- If `disburseB2BWorkflow()` times out during disbursement, the `NetworkException` message contains the `payoutID` — call `queryB2B($payoutId)` before retrying instead of running the workflow again

## Refunds

See [Refunds](refunds.md).
