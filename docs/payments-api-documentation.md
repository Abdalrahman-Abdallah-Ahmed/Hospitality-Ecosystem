# Payments API Documentation

For the frontend's billing screen: paying orders, the payment history, and what happens when an order stays unpaid (spec 036).

**The owner pays every order by hand**, on the provider's checkout page. The platform never charges anyone on its own and never saves a card or a provider token.

**No payment provider is chosen yet.** Until one is, online payment answers `422 online_payment_unavailable`, and a super admin records payments by hand. Everything else on this page (grace, billing suspension, the payment list) already works for hand-recorded payments. `GET /api/subscription` says which case applies with `online_payment_available`.

All endpoints sit under `/api`, behind the usual hotel route stack, except the provider webhook.

## Required Headers

```http
X-API-KEY: {your_api_key}
Authorization: Bearer {login_token}
Accept: application/json
Content-Type: application/json
```

## Who can call what

| Caller | See orders and payments | Pay |
| --- | --- | --- |
| Account owner | Yes | Yes |
| Admin who reaches every hotel of the account | Yes | No (`403`) |
| Admin who reaches only some hotels, employee | No (`403`) | No (`403`) |
| Super admin impersonating a user | Yes | No (`403`) |

Paying **keeps working while the account is read-only** (`expired` or `billing_suspended`), so an unpaid account can always pay its way back.

## Endpoints

| Method | Path | Who | Purpose |
| --- | --- | --- | --- |
| POST | `/subscription/orders/{order}/pay` | owner | Start paying an order |
| GET | `/subscription/payment-attempts/{attempt}` | viewers | Where one payment stands, for the return screen |
| GET | `/subscription/payments` | viewers | Payments, newest first (paginated) |

### POST /subscription/orders/{order}/pay

Optional body: `{ "lang": "ar" | "en" }`, the language of the provider's page. Without it the `Accept-Language` header decides (`ar` or `en`), else English. Any other value is `422`.

| Case | Answer |
| --- | --- |
| Checkout started | `201`, `body: { attempt_id, status: "pending", checkout_url, expires_at, reused: false }`. Send the owner to `checkout_url` with a **full-page redirect** (not an iframe). Nothing changes until the provider confirms; then the order is paid and its effects follow (a first order activates the plan, a top-up adds its credits, an overdue order lifts grace or suspension) |
| The order already has an open checkout page | `200`, the same body for that page, with `reused: true`. No new page is opened |
| No provider configured | `422`, `body.reason = "online_payment_unavailable"` |
| Provider does not take the order's currency | `422`, `body.reason = "currency_not_supported"` |
| Provider unreachable or refuses | `503`, `body.reason = "payment_provider_unavailable"`; the attempt is `failed`, and the owner can try again |
| Order already paid / voided or an adjustment | `409`, `body.reason = "already_paid"` / `"voided"` |
| Another account's order | `404` |

An order has at most one open checkout page: asking again gives the same page back (`reused: true`) until it is 2 minutes from closing. A new page is then opened, and the old attempt stays `pending` until the provider reports on it. If the owner still pays twice, the second payment is kept and flagged to support for a refund; the order is paid once. While a checkout is pending, the order shows `payment_in_progress: true`.

### Coming back from the provider's page

The provider sends the owner back to `BILLING_GATEWAY_RETURN_URL?attempt=<attempt_id>`, the frontend's `/billing/payment-result` screen. Ignore every other query parameter the provider adds: nothing the browser brings back pays an order. The return screen:

1. Calls `GET /subscription/payment-attempts/{attempt_id}` every 3 seconds, for up to 60 seconds, while `status` is `pending`.
2. Shows **paid** when `status` is `succeeded` (or `order_paid` is true).
3. Shows **failed** with `failure_reason` when `status` is `failed`, and a "try again" button: it opens `checkout_url` when it is set (the same page takes more tries), otherwise it calls `/pay` again.
4. Still `pending` after 60 seconds, or `abandoned`: shows "We are confirming your payment. You will get an email when it is received." An `abandoned` attempt had no result 24 hours after its page closed; a payment confirmed later still pays the order, and the order's own **Pay** stays available while it is unpaid.

### GET /subscription/payment-attempts/{attempt} → 200

```json
{
  "attempt_id": "uuid",
  "order_id": "uuid",
  "status": "pending",
  "failure_reason": null,
  "order_paid": false,
  "checkout_url": "https://payments.kashier.io/session/…",
  "expires_at": "2026-12-07T10:30:00+00:00"
}
```

| Field | Meaning |
| --- | --- |
| `status` | `pending`, `succeeded`, `failed` or `abandoned` |
| `failure_reason` | A readable reason, only when `failed` |
| `order_paid` | The order is paid, by this attempt or otherwise |
| `checkout_url`, `expires_at` | The open page, while it is not about to close and the attempt is `pending`, or `failed` with tries left (a page takes up to `BILLING_GATEWAY_FAILED_TRIES_PER_PAGE` declined tries, 3 by default); otherwise `null` |

A pending attempt is first checked with the provider (at most once every 10 seconds), so a payment shows as paid even before the provider's webhook arrives. Works in every subscription state. Another account's attempt is `404`; employees get `403`. No provider name or provider ids are returned.

Pending attempts are also checked with the provider every 5 minutes, and abandoned 24 hours after their page closed with no result. A payment confirmed after that still pays the order.

### GET /subscription/payments → 200 (paginated)

```json
{
  "id": "uuid",
  "order_id": "uuid",
  "order_kind": "period",
  "method": "gateway",
  "reference": "pi_…",
  "amount_minor": 342000,
  "currency": "EGP",
  "received_at": "2026-12-14T10:02:00+00:00",
  "receipt_url": "https://…"
}
```

`method` is `gateway`, `bank_transfer`, `cash`, `cheque` or `other`. `receipt_url` is the provider's receipt, only for `gateway` payments. One payment per order: there are no partial payments.

## Changed responses

### GET /subscription

```json
{
  "state": "grace",
  "billing": {
    "overdue": [{ "currency": "EGP", "total_minor": 342000, "orders": 1 }],
    "oldest_due_at": "2026-12-12T09:00:00+00:00",
    "grace_ends_at": "2026-12-26T09:00:00+00:00",
    "billing_suspended_at": null,
    "billing_suspension_ends_at": null
  },
  "online_payment_available": false
}
```

`billing` is always present; its dates are null outside `grace` and `billing_suspended`.

### Orders

Each order gains `due_at` (null when it can never be overdue), `overdue` (bool), `payment` (null or the payment above) and `payment_in_progress` (bool). `GET /subscription/orders?filter[overdue]=1` lists the overdue ones only.

## When an order stays unpaid

Only **platform orders of a paying account** can fall overdue: `period` (renewal), `upgrade` and `hotel_added` (no longer created since spec 045; an old one still falls due). First orders only delay a plan's start; top-ups and adjustments are never overdue. A cancelled subscription's orders show as overdue but change nothing; if the owner resumes it, the account becomes read-only at once until they are paid.

1. **Due date**: 7 days after the order is created. Until then everything works as normal.
2. **Billing suspension** (`state: billing_suspended`) as soon as the order is overdue (checked every 15 minutes): the account is **read-only**, exactly like an expired trial, but with its own reason. Login and reads work. No AI runs. Renewals pause. Top-ups are refused. The owner and every admin get a `billing.suspended` notice.
3. **Expired** after 60 days of billing suspension (with a reminder 7 days before). The overdue orders stay due, and choosing a plan answers `409 overdue_orders` until they are paid or voided.

**Optional grace.** With `BILLING_GRACE_DAYS` above 0 (it is 0 by default), an overdue order first puts the account in `state: grace` for that many days: everything works as normal, including top-ups; the owner and every admin are told when it starts and 7 days and 1 day before it ends; `POST /subscription/cancel` answers `409 overdue_orders`. The billing suspension starts only when grace ends with an order still overdue. A resumed account then gets its full grace from the resume.

**Paying (or a super admin voiding) the last overdue order restores `active` in the same request**, from `grace` or `billing_suspended`, with a `billing.restored` notice. If the suspension outlasted the billing period, a new period starts at the moment of payment, with its own order. Paying an overdue order of an `expired` account records the payment but does not reactivate it: choose a plan.

A billing suspension is separate from a suspension by a super admin: neither starts nor lifts the other.

The writes refused during a billing suspension answer:

```json
{
  "message": "Your account is read-only because an order is unpaid. Pay the overdue amount to restore it.",
  "code": 402,
  "body": { "reason": "billing_suspended", "state": "billing_suspended" }
}
```

## Notices

By email and in the in-app list (`GET /api/notifications`). `type` values:

| Type | To | When |
| --- | --- | --- |
| `billing.grace_started` | owner and admins | an order fell overdue (only when grace is configured) |
| `billing.grace_reminder` | owner and admins | 7 and 1 days before grace ends (only when grace is configured) |
| `billing.suspended` | owner and admins | an order is overdue (or, with grace, grace ended unpaid): the account is read-only |
| `billing.expiry_reminder` | owner and admins | 7 days before a billing suspension ends the subscription |
| `billing.expired` | owner and admins | the subscription ended for non-payment |
| `billing.restored` | owner and admins | nothing is overdue any more |
| `billing.payment_received` | owner | any payment, online or recorded by hand |

`data` carries `title`, `body`, `account_id`, and where relevant `state`, `grace_ends_at`, `billing_suspension_ends_at`, `overdue`, `order_id`, `total_minor`, `currency`. `title` and `body` are in the recipient's language.

## Provider webhook

`POST /api/billing/webhooks/{provider}` (`/api/billing/webhooks/kashier` for Kashier): for the payment provider, not the frontend. Outside the API key and login: the provider's signature is checked before anything is read. Each event is stored once (resent events change nothing) and processed in the background. Answers `404` while no provider is configured, `400` on a bad signature, `200` otherwise.

For local walkthroughs, `BILLING_GATEWAY_DRIVER=fake` turns on an in-process test provider (never in production).

## Operator setup: Kashier (spec 038)

Kashier is the payment provider. Per environment:

1. Set the environment:

   | Variable | Value |
   | --- | --- |
   | `BILLING_GATEWAY_DRIVER` | `kashier` |
   | `BILLING_GATEWAY_RETURN_URL` | the frontend's payment result screen: `https://app.hospitality-system.online/billing/payment-result`, locally too (Kashier refuses `localhost`). The backend appends `?attempt=<attempt_id>` |
   | `KASHIER_MERCHANT_ID` | from the Kashier dashboard |
   | `KASHIER_SECRET_KEY` | the secret key (creates sessions, reads results) |
   | `KASHIER_API_KEY` | the payment API key of the same mode (checks webhook signatures) |
   | `KASHIER_MODE` | `test` or `live`; the keys must be that mode's |
   | `KASHIER_SESSION_MINUTES` | how long a payment page stays open, default `30` |
   | `KASHIER_ALLOWED_METHODS` | default `card,wallet` |
   | `BILLING_GATEWAY_FAILED_TRIES_PER_PAGE` | declined tries one payment page takes, default `3` |
   | `BILLING_GATEWAY_STATUS_CHECK_HOURS` | how long a pending attempt is checked after its page closed, default `24` |

   Kashier accepts only public HTTPS addresses on a payment page. `BILLING_GATEWAY_RETURN_URL` is its return address, so it is always the deployed frontend's (`https://app.hospitality-system.online/billing/payment-result`), locally too: `localhost` is refused (`400`). The page names `{APP_URL}/api/billing/webhooks/kashier` as its webhook only when `APP_URL` is public HTTPS; locally it is left out, and a payment is confirmed when the return screen asks for the attempt's status, or by the 5-minute check.

   The page request never sends `saveCard`: Kashier's firewall refuses a request naming it. `retrieveSavedCard` is `false`, so no card is saved or reused.

   If the merchant id, either key, or the mode is missing or wrong, online payment answers `online_payment_unavailable` and one warning is logged naming the missing setting.
2. In the Kashier dashboard, add a webhook for the **same mode** pointing at `{APP_URL}/api/billing/webhooks/kashier`, subscribed to `pay`, `refund`, `partial_refund`, `void` and `reversal`. Each payment page also names this address, so payments arrive either way; the dashboard webhook is what reports refunds made in the dashboard. An event arriving by both routes is processed once.
3. Use this Kashier merchant for platform billing only: any other sale on it reaches the webhook and is reported to super admins as unmatched.
4. Refunds are made by a super admin in the Kashier dashboard. The platform records the refund and alerts super admins; the order stays paid.

Test mode: Visa `4508750015741019` (3-D Secure), Mastercard `5123450000000008` (3-D Secure), CVV `100`. Expiry `06/25` approves, `05/25` declines. Wallet `01010101010` (Vodafone Cash).
