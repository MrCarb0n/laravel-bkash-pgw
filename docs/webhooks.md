# Webhooks

bKash delivers real-time payment notifications via AWS SNS to a listener URL you provide during onboarding.

## Setup

1. Deploy your app with the webhook route: `https://yourdomain.com/bkash/webhook`
2. Set `BKASH_WEBHOOK_TOPIC_ARN` to your SNS topic ARN (e.g. `arn:aws:sns:ap-southeast-1:123456789012:bpt_01XXXXXXXXX`) — notifications from any other topic are rejected
3. Share the URL with bKash technical support — they provision the subscription
4. bKash sends a `SubscriptionConfirmation` message; the package verifies it and confirms automatically

The webhook route is registered by `bkash:install`. It must be publicly reachable over HTTPS.

## CSRF exclusion (required)

bKash POSTs from outside your app, so exclude the route from CSRF verification or every notification gets a 419:

In `bootstrap/app.php`:

```php
->withMiddleware(function (Middleware $middleware) {
    $middleware->validateCsrfTokens(except: ['bkash/webhook']);
})
```

## What the package does per request

1. Parses the SNS envelope
2. Verifies the signature (SignatureVersion 1 = SHA1, 2 = SHA256) against the SNS certificate — the certificate URL must be a genuine `sns.<region>.amazonaws.com/SimpleNotificationService-*.pem` host and the `TopicArn` must match `BKASH_WEBHOOK_TOPIC_ARN`
3. Atomically claims the `MessageId`; concurrent duplicates are rejected
4. Dispatches events, and only then marks the message complete. If a listener throws, the claim is released (HTTP 500) so SNS redelivery retries your listener — make listeners idempotent anyway, since a payment can arrive via both callback and webhook

## Events

| Event | Fired when |
|---|---|
| `WebhookReceived` | every valid notification (raw result; transaction data under `payload['data']`) |
| `PaymentCompleted` | inner `transactionStatus = Completed` |
| `PaymentFailed` | inner status `Failed` / `Cancelled` |

```php
// app/Providers/EventServiceProvider.php
protected $listen = [
    \Tiash\LaravelBkash\Events\PaymentCompleted::class => [
        \App\Listeners\FulfillOrder::class,
    ],
];
```

## Payload

```php
class HandleWebhook
{
    public function handle(WebhookReceived $event): void
    {
        $data = $event->payload['data'];

        $data['trxID'];                  // e.g. 4J420ANOXC
        $data['amount'];
        $data['transactionStatus'];
        $data['transactionType'];        // numeric channel code, see constants below
        $data['transactionReference'];   // user-provided reference
        $data['merchantInvoiceNumber'];
    }
}
```

Only successfully completed payments are notified. For more detail, call `Bkash::payment()->search($trxId)`. Refund outcomes are confirmed via the Refund API (`status()`), not webhooks.

## Transaction types

```php
use Tiash\LaravelBkash\Events\WebhookEvent;

WebhookEvent::PAYMENT_API;       // 10002294 — payment via API
WebhookEvent::PAYMENT_QR;        // 10003126 — payment via QR
WebhookEvent::PAYMENT_USSD;      // 10002175 — payment via *247#
WebhookEvent::PAYMENT_BANK;      // 10003476 — payment via bank
WebhookEvent::REDEEM_VOUCHER;    // 10002809
WebhookEvent::M2M_TRANSFER_API;  // 10002264

WebhookEvent::isPayment($type);          // bool
WebhookEvent::getDescription($type);     // "Payment via API"
```

## Coupon payments

Coupon transactions carry extra fields in the message:

- `couponAmount`
- `merchantShareAmount`
- `saleAmount` (original amount before coupon)

## Invalid requests

Requests failing verification return HTTP 400 with the reason. Nothing is dispatched. Listener failures return HTTP 500 so SNS retries delivery.
