# Contract: Billing administration (super admin)

All routes are in `routes/superadmin.php`, under `/api/superadmin`, guarded by the file's
`super_admin` stack. Each write records one platform event
(`EventLogger::recordPlatform('platform.billing.<verb>', …)`) with the super admin as actor.

## Catalogue

| Method | Path | Purpose |
| --- | --- | --- |
| GET, POST | `/credit-rate-sets` | List; create a draft set |
| PUT | `/credit-rate-sets/{set}` | Edit a draft (`422` once published) |
| POST | `/credit-rate-sets/{set}/publish` | Freeze it |
| GET, POST | `/plans` | List (filter `status`); create a draft plan with version 1 |
| GET | `/plans/{plan}` | Plan with all versions and subscriber counts per version |
| PUT | `/plans/{plan}` | Name and description only |
| POST | `/plans/{plan}/versions` | New draft version (copy of current, with changes) |
| PUT | `/plans/{plan}/versions/{version}` | Edit a draft version (`422` once published) |
| POST | `/plans/{plan}/versions/{version}/publish` | Publish; becomes `current_version_id`; plan becomes `published` |
| POST | `/plans/{plan}/retire` | Stop offering it (FR-006) |
| POST | `/plans/{plan}/versions/{version}/migrate` | `{ "to_version_id" }`: every subscriber of `version` moves at its next renewal (US7-2). Returns the count |
| GET, POST | `/topup-packs` | List; create |
| PUT | `/topup-packs/{pack}` | Edit; publish/retire through `status` |
| GET, POST | `/exchange-rates` | List; add `{ currency, usd_per_unit, effective_from }` |

Version request body: `{ currency, included_credits, credit_rate_set_id, bands: [...] }`, with
the band rules in [data-model.md](../data-model.md#plan_versions). `credit_rate_set_id` must be
published.

## An account's subscription

| Method | Path | Body | Purpose |
| --- | --- | --- | --- |
| GET | `/accounts/{account}/subscription` | — | Full view: state, terms incl. credit rates, custom flag, periods, pending, scheduled, migration |
| POST | `/accounts/{account}/subscription/plan` | `{ plan_version_id, apply: "now" \| "renewal", activate_without_payment?: bool }` | Assign or override (US7, US2-1d). From `trial`/`expired` without `activate_without_payment` it creates a pending choice like the owner's |
| PUT | `/accounts/{account}/subscription/custom-terms` | `{ bands?, included_credits?, apply: "now" \| "renewal", reason }` | Set custom terms (snapshot `custom: true`). `renewal` (default) applies from the next period; `now` swaps the terms with no proration |
| DELETE | `/accounts/{account}/subscription/custom-terms` | `{ reason }` | Back to the plan version's terms at next renewal |
| POST | `/accounts/{account}/subscription/extend-trial` | `{ ends_at, reason }` | Only in `trial`; `ends_at` later than now and than the current end |
| PUT | `/accounts/{account}/subscription/trial-hotel-limit` | `{ limit, reason }` | `limit` ≥ 1 |
| GET | `/accounts/{account}/orders` | — | Paginated |
| POST | `/orders/{order}/mark-paid` | `{ reference }` | `SubscriptionPayments::confirmPaid()`; activates on a `first_period` amount. Idempotent: the same reference again returns `200` with no change. `409` for a different reference on a paid amount, or a voided amount |
| POST | `/accounts/{account}/orders/adjustments` | `{ voids_order_id?, net_minor?, reason }` | Void an amount, or add a correction (FR-024) |

## Account list

`GET /accounts` gains filters `filter[subscription_state]` and `filter[plan_id]`, and each
account gains `subscription: { state, plan_code, trial_ends_at, current_period_ends_at, has_custom_terms }`.
`contract_value_monthly` is removed from the account request and resource.

## AI cost (`GET /ai-cost`)

Per account, `margin` becomes:

```json
{
  "revenue": { "amount_minor": 513000, "currency": "EGP", "net_of_vat": true },
  "exchange_rate": { "usd_per_unit": "0.02040000", "effective_from": "2026-12-01" },
  "revenue_usd": 104.65,
  "gross_margin": 92.10, "gross_margin_pct": 88.0,
  "margin_basis": "subscription orders, apportioned by time",
  "margin_unavailable_reason": null
}
```

Reasons when null: no order in range; no exchange rate for the currency. The
whole-calendar-month restriction is removed. This is a breaking change for the super-admin
client (listed in `docs/latest-changes-2026-12-01.md`).
