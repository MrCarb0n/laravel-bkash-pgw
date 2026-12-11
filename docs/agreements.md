# Agreements

An agreement lets a customer authorize recurring payments to your merchant account with only their wallet PIN — no OTP on later charges.

## Flow

1. **Create** → redirect customer to `bkashURL` (response includes both `paymentId` and `agreementId`)
2. Customer enters wallet number + OTP
3. bKash redirects back to your callback with `agreementId`
4. **Execute** the agreementId → `agreementStatus = Completed`
5. Store the `agreementId` — use it for future payments

## Create

```php
$agreement = Bkash::agreement()->create([
    'payerReference' => '01712345678',   // your customer identifier
    'callbackURL'    => route('bkash.callback'),
], 'secondary');

$agreementId = $agreement['agreementId']; // store now; needed to execute
```

Redirect to `$agreement['bkashURL']`.

## Callback / Execute

The built-in callback route detects agreement callbacks (they carry
`agreementId` without `paymentID`), executes the agreement, and fires
`AgreementCompleted` — **not** `PaymentCompleted`, since no payment was made.
Refreshes do not re-fire the event.

To execute manually instead:

```php
$executed = Bkash::agreement()->execute($agreementId);

// $executed['agreementId']      — store this
// $executed['agreementStatus']  — Completed
// $executed['payerAccount']
```

## Status / Cancel

```php
$status = Bkash::agreement()->status($agreementId);
// $status['agreementStatus'] — Active | Cancelled | ...

Bkash::agreement()->cancel($agreementId);
```

## Charge against an agreement

Once the agreement is active, create payments without full checkout — pass
`agreementId` (v2 has no `mode` field):

```php
$payment = Bkash::payment()->create([
    'agreementId'           => $agreementId,
    'callbackURL'           => route('bkash.callback'),
    'amount'                => 250.00,
    'currency'              => 'BDT',
    'intent'                => 'sale',
    'merchantInvoiceNumber' => 'INV_789',
]);
```

This posts to `/payment-with-agreement/create`. Its callback carries both
`paymentID` and `agreementId`; the built-in callback executes it via
`/payment-with-agreement/execute` and fires `PaymentCompleted` as usual.
To execute manually: `Bkash::payment()->executeWithAgreement($paymentId, $agreementId)`.

## Error codes specific to agreements

| Code | Message |
|---|---|
| 2050 | Agreement already exists between payer and merchant |
| 2051 | Invalid Agreement ID |
| 2052 | Agreement is in incomplete state |
| 2053 | Agreement has already been cancelled |
| 2036 | The direct debit mandate is not in Active state |
