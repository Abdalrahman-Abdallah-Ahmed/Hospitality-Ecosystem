# Contract: Account subscription (hotel routes)

All routes are under `/api`, behind the tenant stack. Every body is
`{ message, code, body }` from `apiResponse()`. Amounts are integer minor units with their
`currency`.

| Method | Path | Who | Middleware beyond the stack | Purpose |
| --- | --- | --- | --- | --- |
| GET | `/subscription` | admin of the account | — | Current state, terms, period, pending choice, scheduled change |
| GET | `/plans` | admin | — | Published, non-retired plans (current version each) |
| POST | `/subscription/plan` | **owner** | `not_impersonating`, opts out of `subscription_active` | Choose, upgrade or schedule a downgrade |
| DELETE | `/subscription/scheduled-change` | owner | `not_impersonating` | Cancel a scheduled downgrade |
| POST | `/subscription/cancel` | owner | `not_impersonating` | Cancel at period end |
| POST | `/subscription/resume` | owner | `not_impersonating` | Undo a cancellation before period end |
| GET | `/subscription/orders` | admin | — | Paginated (`GenericIndexRequest`), newest first |
| GET | `/subscription/orders/{order}` | admin | — | One amount with its lines |

Employees get `403` on all of them, whatever their staff role (FR-017). "Admin of the account"
means the owner, or an admin who reaches every hotel of the account; an admin who reaches only
some of them gets `403` on every route here, because orders list every hotel. Another
account's `order` id is `404`.

## GET /subscription → 200

```json
{
  "id": "…", "state": "trial",
  "trial": { "ends_at": "2026-12-15T10:00:00Z", "days_remaining": 14, "credit_allowance": 200, "hotel_limit": 1 },
  "plan": null,
  "terms": null,
  "current_period": null,
  "pending_choice": null,
  "scheduled_change": null,
  "cancel_at_period_end": false,
  "has_custom_terms": false,
  "can_change_plan": true
}
```

Active example fields: `plan: { id, code, name, version }`,
`terms: { currency: "EGP", included_credits: 3000, bands: [{ min_rooms, max_rooms, fee_minor }] }`,
`current_period: { id, starts_at, ends_at, included_credits }`,
`pending_choice: { plan, order_id, total_minor, currency }`,
`scheduled_change: { plan, applies_at }`.
`can_change_plan` is false for non-owners and when `has_custom_terms`. Credit rates are not
shown to hotels (they see credits used, SPEC-111). No provider cost, no exchange rate, ever.

## POST /subscription/plan

Request: `{ "plan_id": "uuid" }`.

| Current state | Comparison | Result | Code |
| --- | --- | --- | --- |
| `trial`, `expired` | — | Pending choice + `first_period` order; a previous unpaid choice is voided | `201`, body = subscription with `pending_choice` |
| `active` | new total fee > current | Upgrade applied now; `upgrade` order | `200`, body = subscription + `order` |
| `active` | ≤ current | Scheduled for `current_period.ends_at` (replaces an earlier one) | `202`, body = subscription |
| `grace`, `billing_suspended` (SPEC-112) | — | Same as `active`; the outstanding amount stays due | as `active` |
| `cancelled` | — | `422` "Resume the subscription before changing plan" | |
| any | same plan version as current | `422` | |
| `has_custom_terms` | — | `409`, `body.reason = "custom_terms"` | |
| plan not published, retired, or other currency | — | `422` | |

## POST /subscription/cancel → 200

`active` only; else `422`. Sets `cancel_at_period_end`, state `cancelled`, clears any scheduled
change. Allowed with custom terms.

## POST /subscription/resume → 200

`cancelled` before `current_period.ends_at` only; else `422`.

## GET /subscription/orders/{id} → 200

```json
{
  "id": "…", "kind": "period", "currency": "EGP",
  "service_from": "…", "service_to": "…",
  "lines": [
    { "hotel_id": "…", "hotel_name": "Nile View", "room_count": 12,
      "band": { "min_rooms": 0, "max_rooms": 30 }, "fee_minor": 150000,
      "proration": { "numerator": 1, "denominator": 1 }, "net_minor": 150000 }
  ],
  "net_minor": 450000, "vat_rate": "0.1400", "vat_minor": 63000, "total_minor": 513000,
  "paid_at": null, "voids_order_id": null, "reason": null
}
```

## Refusals that any hotel route can now return

| Code | `body.reason` | When |
| --- | --- | --- |
| `402` | `subscription_inactive` (+ `body.state`) | A non-GET request while the account is read-only (FR-015). Not returned for routes that opt out |
| `409` | `custom_terms` | Self-serve plan change with custom terms (FR-018a) |

## Registration (`POST /api/register`)

Unchanged request. The response's `user` gains nothing; the client reads the trial from
`GET /api/subscription` after login.
