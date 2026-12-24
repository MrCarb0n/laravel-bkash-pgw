# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.0.2] - 2026-12-25

Patch release: aligns docs with the current bKash v2 developer portal, removes dead code, and drops error suppression.

### Changed

- Doc links now point to `developer.bka.sh/v2/docs/...` (create-payment-3, create-agreement-1, refund, refund-status)
- Removed unused `@deprecated` `TokenizedPaymentApi::MODE_CHECKOUT` and `MODE_AGREEMENT_PAYMENT` constants (`mode` is a v2 response field, not a request parameter)

### Fixed

- Removed `@file_get_contents()` error suppression in `SnsCertificateStore` and `WebhookController::confirmSubscription`

## [2.0.1] - 2026-12-13

Patch release: lock-hash sync, repo-wide formatting, and CI workflow that were
initially re-tagged into v2.0.0; the v2.0.0 tag was restored to its originally
published commit for Packagist immutability.

### Fixed

- `composer.lock` content-hash synced with `composer.json`
- php-cs-fixer runs on PHP 8.6 (`setUnsupportedPhpVersionAllowed`); codebase formatted repo-wide (no behavior change)

### Added

- GitHub Actions CI matrix: PHP 8.3–8.5 × Laravel 12–13 (tests, PHPStan, cs-fixer dry-run)

## [2.0.0] - 2026-12-12

Breaking: Tokenized Checkout moved from the legacy `v1.2.0-beta` contract to the
current v2 API (`/v2/tokenized-checkout/...`, JSON `paymentId`/`trxId`/`agreementId`,
errors via `externalCode`/`errorMessageEn`). No `mode` field is sent anymore.
Payout endpoints remain on the legacy families (no v2 successor in current docs).

### Changed (breaking)

- PHP ^8.3, Laravel ^12|^13, Guzzle ^7|^8; `minimum-stability: stable`; dependencies updated (Laravel 13, Guzzle 8, PHPUnit 12, zero `composer audit` advisories)
- `TokenizedPaymentApi`: `create()` posts to `/payment/create` (or `/payment-with-agreement/create` when `agreementId` is passed); `execute()`/`query()` use `paymentId`; `search()` key is `trxId`; new `executeWithAgreement()`
- `AgreementApi`: v2 flow — create returns `agreementId`; `execute()`/`status()`/`cancel()` (new) take `agreementId`
- Callback: agreement callbacks fire new `AgreementCompleted` event instead of `PaymentCompleted`; payment callbacks deduplicate completion events by transaction for 90 days
- `Amount::format()` throws `InvalidArgumentException` on malformed/negative amounts instead of silently truncating (`"1,000.00"` no longer becomes `"1.00"`)
- `bkash:install` no longer publishes with `--force` (won't overwrite your edits)
- Removed `Credentials::all()` and the unused `log` config section
- `TokenCache` now requires the concrete `Illuminate\Cache\Repository` (it calls `getStore()` for lock support) instead of the cache contract
- API class constructors (`TokenizedPaymentApi`, `AgreementApi`, `RefundApi`, `PayoutApi`) no longer take a `Credentials` argument — the token manager owns credentials

### Security

- SNS verification: genuine `sns.*.amazonaws.com/SimpleNotificationService-*.pem` certificates only (no attacker S3 hosts), AWS-canonical string-to-sign for Notification and SubscriptionConfirmation, SignatureVersion 2 (SHA256) supported, `BKASH_WEBHOOK_TOPIC_ARN` required in production and enforced
- SNS dedup is two-phase (atomic claim → complete after listeners succeed; listener failure releases the claim for redelivery)
- Subscription confirmation URL host validated strictly; no redirects followed
- Token acquisition uses an owner-aware cache lock (no parallel grants while a slow grant is in flight), refresh tokens retained 30 days and rotated automatically, token cache scoped per environment

### Fixed

- Error handling understands v2 `externalCode` on HTTP 200 and HTTP 4xx (previously refund errors could pass as success or lose their code)
- HTTP retries actually match the read-only POST endpoints and retry transient 5xx there; execute/create/refund/payout are never retried
- `disburseB2BWorkflow()` failures now carry the `payoutID` so callers can query before retrying
- Error code map rebuilt from the official bKash tables
- Docs: event examples use `$event->payload`; requirements and going-live updated
- Callback: listener failures release the event dedup mark (replay can deliver again); agreement callbacks fall back to status query on execute timeout
- Webhook: failed subscription fetches release the claim (500) for SNS redelivery; unexpected verification errors no longer echo internal messages
- Auth: a `401`/`2079` rejection force-refreshes the token and retries once (revoked-token recovery)
- Amount: float amounts with fractional cents are rejected instead of silently rounding
- `queryB2B()` corrected to the shape used by bKash's official tokenized-checkout JS: `GET /payout/query/{payoutID}` (was POST with a JSON body); payout initiate/query and the `b2b` route verified live against sandbox
- B2C payouts now authenticate via a separate Checkout-API token manager (optional per-account `checkout_*` credentials, falling back to the main credentials) — sandbox-verified that the checkout host rejects tokenized-host credentials

## [1.0.0] - 2026-09-09

First stable release. Every endpoint verified live against sandbox except
payout fund movement and SNS delivery (routing verified; need bKash-side
enablement — see notes in docs/payouts.md and docs/webhooks.md).

### Added

- Token grant and refresh with shared per-account cache (TTL = `expires_in` − buffer, lock against duplicate grants; refresh sends full credentials per official docs)
- Payments: create, execute (idempotent), query status, search by trxID; forwards `merchantAssociationInfo` when provided
- Refunds: full or partial (up to 10 per transaction) with refund status lookup, via documented v2 endpoints
- Agreements: create (mode 0000), execute via shared `/checkout/execute`, status
- Payouts: B2C disbursement on the Checkout host; B2B initiate, disburse, query, and one-call workflow (paths verified live against sandbox)
- Configurable API base URLs (`base_urls` + `BKASH_*_BASE_URL` env overrides)
- SNS webhook endpoint: RSA-SHA1 signature verification, certificate host allowlist, MessageId deduplication, automatic subscription confirmation
- Redirect callback endpoint: executes the payment (single-use execute call is the verification), multi-account support via `account` query parameter
- Events: `PaymentCompleted`, `PaymentFailed`, `RefundCompleted`, `WebhookReceived`
- Error code map: 150+ bKash error codes translated to readable messages
- Webhook transaction type constants with helpers (`isPayment`, `isM2M`, `isB2B`)
- Amount formatter producing two-decimal strings
- HTTP retry on GET and idempotent POST endpoints
- 4xx response handling mapped to `ApiException` (numeric code preserved)
- Atomic idempotency via `cache::add()`
- Artisan commands: `bkash:install`, `bkash:test-sandbox`
- `composer test` and `composer analyse` scripts
- Per-topic guides under `docs/`; CSRF-exclusion note for the webhook route

### Compatibility

- PHP 7.4–8.3
- Laravel 6–12

[1.0.0]: https://github.com/MrCarb0n/laravel-bkash-pgw/releases/tag/v1.0.0
