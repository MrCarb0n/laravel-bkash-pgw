# Error handling

## Exceptions

| Exception | When |
|---|---|
| `ApiException` | bKash returned an error payload or HTTP 4xx (v2: `externalCode`/`errorMessageEn`; legacy `errorCode`/`statusCode` still understood) |
| `NetworkException` | HTTP 5xx, timeout, empty body, non-JSON body |
| `SignatureException` | invalid callback/webhook signature |
| `BkashException` | base class for all of the above |

```php
use Tiash\LaravelBkash\Exceptions\ApiException;
use Tiash\LaravelBkash\Exceptions\NetworkException;
use Tiash\LaravelBkash\Exceptions\SignatureException;

try {
    $response = Bkash::payment()->create([...]);
} catch (ApiException $e) {
    $e->getErrorCode();    // '2023'
    $e->getMessage();      // 'Insufficient Balance'
    $e->getRawResponse();  // full response array
} catch (NetworkException $e) {
    report($e);            // transient — safe to retry for idempotent calls
} catch (SignatureException $e) {
    // do not retry — someone sent a bad request
}
```

`ApiException` also exposes the code via `$e->getCode()` when it is numeric.

## Error code map

Official bKash codes are mapped to readable messages; unknown codes keep bKash's own message. Examples:

| Code | Message |
|---|---|
| 2001 | Invalid App Key |
| 2002 | Invalid Payment ID |
| 2023 | Insufficient Balance |
| 2033 | Transaction not found |
| 2050 | Agreement already exists between payer and merchant |
| 2062 | The payment has already been completed |
| 2071 | Refund window expired |
| 2086 | Invalid payout ID |

Unknown codes fall back to bKash's original `errorMessage` / `statusMessage`.

Full map: `src/Exceptions/ErrorCodeMap.php`.

## Retries

The HTTP layer retries automatically (config: `bkash.http.retry`, default 2) on:

- GET requests (B2B payout query)
- Read-only POST endpoints: payment query, transaction search, agreement query, refund status

Money-moving POSTs (create, execute, refund, payout) are never retried. If execute times out, call `query()` — bKash allows only one execute attempt per paymentId.

Separately, an auth rejection (`401` / error `2079`, e.g. a token revoked by credential rotation) force-refreshes the token and retries the call exactly once — the first attempt was rejected before any money moved.

## Timeouts

Defaults from `config/bkash.php`:

```php
'http' => [
    'timeout'         => 30,
    'connect_timeout' => 10,
    'retry'           => 2,
],
```

bKash recommends a 30-second timeout. If a refund times out, check its status instead of re-submitting.
