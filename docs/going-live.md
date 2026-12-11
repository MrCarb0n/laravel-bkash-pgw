# Going live

## Checklist

1. Set `BKASH_SANDBOX=false` in `.env`
2. Replace credentials with production values (app key/secret, username, password)
3. Whitelist your server's static IP with bKash — production API calls fail without it
4. Use HTTPS for `BKASH_CALLBACK_URL` and the webhook URL (no localhost)
5. Set `BKASH_WEBHOOK_TOPIC_ARN` to your SNS topic ARN — notifications from any other topic are rejected (the package refuses to boot in production without it)
6. Share `https://yourdomain.com/bkash/webhook` with bKash support to provision notifications
7. Run one real transaction end-to-end and confirm the `PaymentCompleted` listener fires

The base URL switches automatically:

- Sandbox: `https://tokenized.sandbox.bka.sh/{api_version}/tokenized`
- Production: `https://tokenized.pay.bka.sh/{api_version}/tokenized`

When bKash ships a new API version, change `api_version` in `config/bkash.php`.

## Production validation

In production the package validates config at boot and throws if any account is missing `app_key`, `app_secret`, `username`, or `password`, or if `callback_url`/`webhook_topic_arn` is empty. Nothing fails silently.

## Operational notes

- **Tokens** are cached per account and environment; expired access tokens rotate via the stored refresh token (max 2 grant+refresh calls/hour per bKash limits). A lock prevents concurrent workers from requesting duplicate grants.
- **paymentId** expires after 24 hours and allows one execute attempt only — after a timeout, query its status instead of retrying execute.
- **Webhook dedup** keys live in cache for 24h and a notification is only marked complete after your listeners succeed (a throwing listener releases the claim so SNS redelivery retries it). Use a persistent store (redis/memcached) in production so dedup survives deploys.
- Monitor for `ApiException` codes `2100–2103` (system maintenance/unavailable) — treat as transient.

## Upgrading from sandbox

No code changes needed — only `.env` values differ between sandbox and production.
