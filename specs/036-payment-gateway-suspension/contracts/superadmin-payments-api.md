# Contract: Super-admin payments API

Routes in `routes/superadmin.php` (prefix `api/superadmin`, `super_admin` guard on the whole
file). Every write records a platform event with the super admin as actor.

## Changed

### `GET /accounts/{account}/subscription`

Gains the same `billing` block as the tenant view, plus `payment_method` (with `provider`)
and `online_payment_provider` (driver name).

### `GET /accounts` / `GET /accounts/{account}` (`AccountResource`)

The `subscription` block gains `state` (already there), `grace_ends_at`,
`billing_suspended_at`; the manual `suspended_*` fields stay separate (FR-021).

### `POST /orders/{order}/mark-paid`

Kept. Now records a payment with `method: other`, `received_at: now` and the super admin as
`recorded_by`. Same answers as today.

## New

| Method | Path | Notes |
| --- | --- | --- |
| `POST` | `/orders/{order}/payments` | record a manual payment |
| `GET` | `/accounts/{account}/payments` | payments, newest first, `GenericQuery` |
| `GET` | `/accounts/{account}/payment-attempts` | attempts, any status |
| `GET` | `/accounts/{account}/gateway-events` | the account's matched events |
| `GET` | `/gateway-events` | platform-wide; `filter[status]=unmatched|mismatch|failed`, `filter[type]=refunded|disputed` |
| `GET` | `/gateway-events/{event}` | one event with its `payload` |
| `POST` | `/accounts/{account}/subscription/extend-grace` | move `grace_ends_at` later |
| `GET` | `/billing/overdue` | accounts in `grace` or `billing_suspended` |

### `POST /orders/{order}/payments`

```json
{ "method": "bank_transfer", "reference": "CIB-2026-1201", "received_at": "2026-12-04", "note": "…" }
```

- `method`: `bank_transfer` | `cash` | `cheque` | `other` (required; `gateway` is refused).
- `reference`: required, ≤ 255. `received_at`: required date, not in the future. `note`: ≤ 1000.
- `201` with the order (`payment` filled). Same reference again → `200`, no change.
  Different reference on a paid order → `409 already_paid`. Voided or adjustment → `409 voided`.
- Effects as for a gateway payment: activation, top-up grant, lifting grace or suspension.

### `POST /accounts/{account}/subscription/extend-grace`

`{ "ends_at": "2027-01-02T00:00:00Z", "reason": "…" }`. `422` unless the subscription is in
`grace` and `ends_at` is later than both now and the current `grace_ends_at`. `200` with the
subscription.

### `GET /billing/overdue`

```json
{
  "account_id": "…", "account_name": "…",
  "state": "billing_suspended",
  "overdue": [{ "currency": "EGP", "total_minor": 342000, "orders": 2 }],
  "oldest_due_at": "…", "grace_ends_at": "…",
  "billing_suspended_at": "…", "billing_suspension_ends_at": "…",
  "manually_suspended": false
}
```

Filter `filter[state]=grace|billing_suspended`; sort `oldest_due_at` (default) or
`-total`. Plain array body (cross-account report, as other super-admin reports).
