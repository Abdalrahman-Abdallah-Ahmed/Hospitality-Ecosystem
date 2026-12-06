# Contract: Hotel-facing payments API changes (spec 038)

These routes sit in the tenant group in `routes/api.php` and use the full tenant stack. Every
response has the shape `{ message, code, body }`. This document lists only what changes from
[spec 036](../../036-payment-gateway-suspension/contracts/payments-api.md).

## Changed: `POST /api/subscription/orders/{order}/pay`

Request (optional): `{ "lang": "ar" | "en" }`, the language of Kashier's page. Without it the
`Accept-Language` header decides (`ar` or `en`), else English.

| Case | Answer |
| --- | --- |
| new session opened | `201`, `body: { attempt_id, status: "pending", checkout_url, expires_at, reused: false }` |
| an open session exists (FR-002a) | `200`, same body with `reused: true`; no provider call |
| provider unreachable or error | `503`, `body: { reason: "payment_provider_unavailable" }`; the attempt is `failed` |
| Kashier selected but not configured | `422`, `body: { reason: "online_payment_unavailable" }` |
| currency not EGP/USD/GBP/EUR | `422`, `body: { reason: "currency_not_supported" }` |

The other answers (`already_paid`, `voided`, owner only, `not_impersonating`, allowed in
read-only states) are unchanged.

The frontend sends the browser to `checkout_url` with a full-page redirect. There is no
iframe.

## New: `GET /api/subscription/payment-attempts/{attempt}`

| | |
| --- | --- |
| Who | any admin of the account (`SubscriptionPolicy::view`); employees `403` |
| Scope | only the account's own attempts; any other id → `404` |
| Read-only states | works (a `GET`) |
| Side effect | if `pending`, asks the provider for the result first, at most once per 10 s per attempt |

```json
{
  "attempt_id": "9f…",
  "order_id": "4c…",
  "status": "pending",
  "failure_reason": null,
  "order_paid": false,
  "checkout_url": "https://payments.kashier.io/session/…",
  "expires_at": "2026-12-06T10:30:00Z"
}
```

- `status` is one of `pending`, `succeeded`, `failed`, `abandoned`.
- `failure_reason` is Kashier's message, set only when the attempt is `failed`.
- `checkout_url` and `expires_at` are present while the session is still open and the attempt
  is `pending`, or `failed` with tries left (review fix: a declined card leaves the page open);
  otherwise they are `null`.
- The response shows no provider name, session id, transaction id or payload.

### Return step (frontend)

1. Kashier sends the owner back to `BILLING_GATEWAY_RETURN_URL?attempt=<id>`. Any other
   query parameters Kashier adds are ignored.
2. The screen calls the route above every 3 s for up to 60 s while `status` is `pending`.
3. It then shows the result:
   - **paid** when the status is `succeeded`
   - **failed** when the status is `failed`, with `failure_reason` and a "try again" button
     that calls `/pay`
   - **"we're confirming your payment, you'll get an email"** when the status is still
     `pending`

## Webhook

`POST /api/billing/webhooks/kashier` uses the existing route and controller with the
`kashier` driver.

| Case | Answer |
| --- | --- |
| `x-kashier-signature` missing or wrong, or key fields unsigned | `400`, nothing stored, one warning log line |
| new transaction event | `200`, stored, processed in the background |
| same `{event}:{transactionId}:{status}` again (per-session, dashboard, or after a status check) | `200`, not processed again |
| driver is not `kashier` | `404` |

## Operator setup (documented, not an API)

Do this in each environment:

1. Set the `KASHIER_*` env vars and `BILLING_GATEWAY_DRIVER=kashier`.
2. Add a Kashier dashboard webhook for the matching mode, pointing at
   `{APP_URL}/api/billing/webhooks/kashier`.
3. Subscribe that webhook to `pay`, `refund`, `partial_refund`, `void` and `reversal`.
