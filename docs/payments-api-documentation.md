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
| GET | `/subscription/payments` | viewers | Payments, newest first (paginated) |

### POST /subscription/orders/{order}/pay

No request body.

| Case | Answer |
| --- | --- |
| Checkout started | `201`, `body: { attempt_id, status: "pending", checkout_url, expires_at }`. Send the owner to `checkout_url`. Nothing changes until the provider confirms; then the order is paid and its effects follow (a first order activates the plan, a top-up adds its credits, an overdue order lifts grace or suspension) |
| No provider configured | `422`, `body.reason = "online_payment_unavailable"` |
| Provider does not take the order's currency | `422`, `body.reason = "currency_not_supported"` |
| Provider unreachable | `503`, `body.reason = "payment_provider_unavailable"` |
| Order already paid / voided or an adjustment | `409`, `body.reason = "already_paid"` / `"voided"` |
| Another account's order | `404` |

Starting a new checkout of the same order abandons the previous checkout page. If the owner still pays both, the second payment is kept and flagged to support for a refund; the order is paid once. While a checkout is pending, the order shows `payment_in_progress: true`.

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

Only **platform orders of a paying account** can fall overdue: `period` (renewal), `upgrade` and `hotel_added`. First orders only delay a plan's start; top-ups and adjustments are never overdue. A cancelled subscription's orders show as overdue but change nothing; if the owner resumes it, the account becomes read-only at once until they are paid.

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

`data` carries `title`, `body`, `account_id`, and where relevant `state`, `grace_ends_at`, `billing_suspension_ends_at`, `overdue`, `order_id`, `total_minor`, `currency`. English only.

## Provider webhook

`POST /api/billing/webhooks/{provider}`: for the payment provider, not the frontend. Outside the API key and login: the provider's signature is checked before anything is read. Each event is stored once (resent events change nothing) and processed in the background. Answers `404` while no provider is configured, `400` on a bad signature, `200` otherwise.

For local walkthroughs, `BILLING_GATEWAY_DRIVER=fake` turns on an in-process test provider (never in production).
