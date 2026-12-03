# Contract: AI credits (super admin)

All routes are in `routes/superadmin.php` (prefix `/api/superadmin`, guarded by `super_admin`
for the whole file). Bodies are `{ message, code, body }`. A super admin sees credits and, where
noted, provider cost; hotels never do.

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/accounts/{account}/credits` | Same body as hotel `GET /credits`, every hotel, plus `rate_set` |
| GET | `/accounts/{account}/credits/entries` | Full ledger, with `rate`, `credit_rate_set_id`, `meter_event_id`, `actor` |
| POST | `/accounts/{account}/credits/adjustments` | Add or remove credits with a reason |
| GET | `/accounts/{account}/credits/reconciliation` | Meter events vs debits vs AI usage logs, and cache vs rebuild |
| GET | `/credits/accounts` | Accounts by balance |

Another account id that doesn't exist is `404`. The routes write `billing.credits_*` platform
events with the super admin as actor.

## POST /accounts/{account}/credits/adjustments

Request: `{ "credits": 100, "reason": "Goodwill: outage on 2 Dec", "expires_at": "2027-12-02" }`.
`credits` is a non-zero integer; `reason` required (≤ 500 chars); `expires_at` optional, only for
positive values, default 12 months.

| Case | Result |
| --- | --- |
| `credits > 0` | `201`, a `manual` grant and an `adjustment_grant` entry; repays any overdraft first |
| `credits < 0`, balance stays ≥ 0 | `201`, `adjustment_debit` entries drawn in spend order |
| `credits < 0`, balance would go below 0 | `422`, `body.reason = "below_zero"`, `body.balance` |
| `credits = 0`, no reason | `422` |

## GET /accounts/{account}/credits/reconciliation

Query: `from`, `to` (dates, required; at most 92 days).

```json
{
  "from": "2026-12-01", "to": "2026-12-31",
  "by_feature": [
    { "feature_code": "ai_messages", "metered_quantity": 1800, "expected_credits": 1800,
      "debited_credits": 1799, "ai_runs_succeeded": 1802, "mismatches": 3 }
  ],
  "mismatches": [
    { "type": "meter_without_debit", "meter_event_id": "…", "feature_code": "ai_messages", "occurred_at": "…" },
    { "type": "usage_without_meter", "ai_run_id": "…", "agent": "concierge", "occurred_at": "…" },
    { "type": "amount_mismatch", "entry_id": "…", "expected": 2, "debited": 1 },
    { "type": "unpriced", "meter_event_id": "…" }
  ],
  "balance": { "cached": 1250, "rebuilt": 1250, "matches": true }
}
```

Mismatch types are defined in [research R9](../research.md#r9-reconciliation). The list is
capped at 500 entries with `truncated: true`.

## GET /credits/accounts

Query: `filter[at_or_below_zero]=1`, `filter[below_percent]=20`, `sort=balance|-balance|used_percent`,
`page`, `per_page`.

```json
{ "data": [ { "account_id": "…", "name": "…", "subscription_state": "active", "balance": -4,
              "used_percent": 100, "period_ends_at": "…" } ] }
```
