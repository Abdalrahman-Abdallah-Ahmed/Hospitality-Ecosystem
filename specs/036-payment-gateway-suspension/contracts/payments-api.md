# Contract: Hotel-facing payments API

Tenant routes in `routes/api.php`, full tenant stack. All responses use
`{ message, code, body }`. "Admin" = any admin of the account (`SubscriptionPolicy::view`);
"owner" = the account owner (`SubscriptionPolicy::change`). Employees get `403`.

## Changed responses

### `GET /api/subscription` — `SubscriptionResource` gains

```json
{
  "state": "grace",
  "billing": {
    "overdue": [{ "currency": "EGP", "total_minor": 342000, "orders": 1 }],
    "oldest_due_at": "2026-12-12T09:00:00Z",
    "grace_ends_at": "2026-12-26T09:00:00Z",
    "billing_suspended_at": null,
    "billing_suspension_ends_at": null
  },
  "payment_method": { "brand": "visa", "last_four": "4242", "exp_month": 8, "exp_year": 2028 },
  "online_payment_available": false
}
```

`billing` is present in every state; its dates are null outside `grace` /
`billing_suspended`. `payment_method` is null when none is saved.

### `GET /api/subscription/orders[/{order}]` — `OrderResource` gains

`due_at` (nullable), `overdue` (bool), `payment` (null or the payment object below),
`payment_in_progress` (bool: a `pending` attempt exists). Filter `filter[overdue]=1`.

### `402` from any write in `billing_suspended`

```json
{ "message": "…", "code": 402, "body": { "reason": "billing_suspended", "state": "billing_suspended" } }
```

`expired` keeps `reason: subscription_inactive`. AI refusals for a billing-suspended account
carry `reason: billing_suspended` where a reason is returned (advisor `402`).

### `POST /api/subscription/plan` from `expired` with overdue orders

`409`, `body: { reason: "overdue_orders", overdue: [{ currency, total_minor, orders }] }` (FR-019a).

### `POST /api/subscription/topups`

Allowed in `active` and `grace` (was `active` only). Other states keep the existing `409`.

## New routes

| Method | Path | Who | Read-only states | Notes |
| --- | --- | --- | --- | --- |
| `POST` | `/api/subscription/orders/{order}/pay` | owner, `not_impersonating` | allowed (opts out of `subscription_active`) | start a payment |
| `GET` | `/api/subscription/payments` | admin | — | paginated, `GenericQuery` |
| `POST` | `/api/subscription/payment-method/setup` | owner, `not_impersonating` | allowed | start saving a method |
| `DELETE` | `/api/subscription/payment-method` | owner, `not_impersonating` | allowed | remove the saved method |

### `POST /api/subscription/orders/{order}/pay`

Request: `{ "using": "checkout" | "saved_method" }` (default `checkout`).

| Case | Answer |
| --- | --- |
| checkout started | `201`, `body: { attempt_id, status: "pending", checkout_url, expires_at }` |
| saved method charged, succeeded | `200`, `body: { attempt_id, status: "succeeded", order }` |
| saved method charged, failed | `422`, `body: { reason: "payment_failed", attempt_id, failure_reason }` (an owner-started charge does not count as the one automatic charge, and does not itself start grace) |
| saved method, pending | `202`, `body: { attempt_id, status: "pending" }` |
| no provider (`none`) | `422`, `body: { reason: "online_payment_unavailable" }` |
| currency not supported by provider | `422`, `body: { reason: "currency_not_supported" }` |
| `saved_method` with none saved | `422`, `body: { reason: "no_payment_method" }` |
| order paid, voided, an adjustment, or of another account | `409` `already_paid` / `voided`; another account's order `404` |

### `GET /api/subscription/payments`

```json
{
  "id": "…", "order_id": "…", "order_kind": "period",
  "method": "gateway", "reference": "pi_…",
  "amount_minor": 342000, "currency": "EGP",
  "received_at": "2026-12-14T10:02:00Z",
  "receipt_url": "https://…" 
}
```

No provider name, token, fee, attempt details or payload (FR-028).

### `POST /api/subscription/payment-method/setup`

`201`, `body: { checkout_url, expires_at }`. The method appears once the provider's
`method_saved` event is processed. `none` → `422 online_payment_unavailable`.

### `DELETE /api/subscription/payment-method`

`200`; later orders are not charged automatically. `404` when none is saved.

## Webhook

| Method | Path | Auth |
| --- | --- | --- |
| `POST` | `/api/billing/webhooks/{provider}` | provider signature only; outside `api.key` and login; `throttle:120,1` |

| Case | Answer |
| --- | --- |
| `{provider}` is not the configured driver, or the driver is `none` | `404` |
| signature missing or wrong | `400`, nothing stored, one warning log line |
| new event | `200`, stored, processed in the background |
| repeated event | `200`, not processed again |

The body is never echoed back.

## In-app notification types (the spec 035 list)

`billing.grace_started`, `billing.grace_reminder`, `billing.suspended`,
`billing.expiry_reminder`, `billing.expired`, `billing.restored`, `billing.payment_failed`,
`billing.payment_received`. `data` carries `title`, `body`, `account_id`, and where relevant
`order_id`, `total_minor`, `currency`, `grace_ends_at`, `billing_suspension_ends_at`.
