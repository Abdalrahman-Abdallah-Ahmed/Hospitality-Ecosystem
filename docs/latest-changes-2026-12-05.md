# Latest changes — 2026-12-05

## Payments and billing suspension (spec 036)

Orders can now be paid (online once a provider is chosen; by hand by a super admin until then), and unpaid platform orders have a consequence: 7 days after the order the account becomes read-only (a billing suspension) until it is paid. There is no grace period by default. Details: [payments-api-documentation.md](payments-api-documentation.md).

### Breaking: a second `402` reason, `billing_suspended`

A write by a billing-suspended account answers:

```json
{ "message": "…", "code": 402, "body": { "reason": "billing_suspended", "state": "billing_suspended" } }
```

`402` now has three reasons. **Branch on `body.reason`**: `subscription_inactive` → choose a plan; `credits_exhausted` → credits and top-ups; `billing_suspended` → pay the overdue orders (`GET /api/subscription/orders?filter[overdue]=1`, then `POST /api/subscription/orders/{order}/pay`). The advisor's refusal for a billing-suspended account also carries `reason: "billing_suspended"`.

### Breaking: two new subscription states in use

`state` can now be `billing_suspended` (read-only), and `grace` (everything works; show the overdue amount and `billing.grace_ends_at`) only if a grace period is configured, which it is not by default. Both existed in the enum since spec 034 but were never set.

### Breaking: choosing a plan from `expired` can answer `409 overdue_orders`

When an account expired after a billing suspension, `POST /api/subscription/plan` answers `409` with `body: { reason: "overdue_orders", overdue: [{ currency, total_minor, orders }] }` until the overdue orders are paid or voided.

### Changed: top-ups during grace

`POST /api/subscription/topups` now works in `grace` as well as `active`.

### New fields

| Where | Field |
| --- | --- |
| `GET /api/subscription` | `billing: { overdue, oldest_due_at, grace_ends_at, billing_suspended_at, billing_suspension_ends_at }`, `online_payment_available` |
| Orders | `due_at`, `overdue`, `payment`, `payment_in_progress`; filter `filter[overdue]=1` |
| Super-admin accounts | `subscription.grace_ends_at`, `subscription.billing_suspended_at` |

### New endpoints

- `POST /api/subscription/orders/{order}/pay` (opens the provider's checkout page; the owner pays every order by hand, nothing is charged automatically and no card is saved), `GET /api/subscription/payments`.
- Super admin: `POST /orders/{order}/payments`, `GET /accounts/{account}/payments`, `/payment-attempts`, `/gateway-events`, `POST /accounts/{account}/subscription/extend-grace`, `GET /gateway-events`, `GET /gateway-events/{event}`, `GET /billing/overdue`. See [superadmin-billing-api-documentation.md](superadmin-billing-api-documentation.md).

### New in-app notification types

`billing.grace_started`, `billing.grace_reminder`, `billing.suspended`, `billing.expiry_reminder`, `billing.expired`, `billing.restored`, `billing.payment_received`.
