# AI Credits API Documentation

> **Language (spec 053):** `message` and `errors` follow the `X-Locale` header; codes and data never change. See [localization.md](localization.md).

For the frontend's credits screen: an account's AI credit balance, its history, credits used, and buying top-ups (spec 035).

Every AI action costs a fixed number of credits (a guest reply, a recommendation, an insight run…). Credits come from the trial, each paid plan period, each month on the **Free plan** (spec 044: a small allowance, `source: "plan_period"`, for the concierge only; what is left of it expires when a paid plan starts), upgrades, top-up packs, and a one-time **onboarding allowance** per hotel for indexing its knowledge documents. All hotels of an account share one balance.

When the balance reaches **0**:

- optional AI stops: insights, the admin advisor, recommendation generation, guest memory extraction, proactive messages, and knowledge indexing once the hotel's onboarding allowance is used up;
- guests on WhatsApp get a short fixed reply (at most once a day) and every message is passed to staff as an escalation task;
- nothing else stops: reservations, stays, check-in/out, bookings, tasks, rooms, housekeeping, imports and exports keep working.

An action already running when the balance hits 0 finishes, so the balance can go slightly **negative**; the next credits added pay that back first.

All endpoints sit under `/api`, behind the usual hotel route stack. Credits are shown **as credits only**: never provider cost, prices per action, USD or exchange rates.

## Required Headers

```http
X-API-KEY: {your_api_key}
Authorization: Bearer {login_token}
Accept: application/json
Content-Type: application/json
```

## Who can call what

| Caller | Balance, history, usage, packs | Buy a top-up |
| --- | --- | --- |
| Account owner | Yes, every hotel | Yes |
| Admin of one or more of the account's hotels | Yes: the account total and grants, plus **only their hotels'** usage, history lines and onboarding allowance | No (`403`) |
| Employee, whatever their staff role | No (`403`) | No (`403`) |
| Super admin impersonating a user | Yes | No (`403`) |

Credits are not a grantable staff permission.

## Endpoints

| Method | Path | Who | Purpose |
| --- | --- | --- | --- |
| GET | `/credits` | admins | Balance, grants, onboarding allowances, this period's use |
| GET | `/credits/entries` | admins | Ledger history, paginated |
| GET | `/credits/usage` | admins | Credits used per AI action and per hotel |
| GET | `/topup-packs` | admins | Published top-up packs |
| POST | `/subscription/topups` | owner | Buy a pack: creates a `topup` order |

### GET /credits → 200

```json
{
  "balance": 1250,
  "state": "available",
  "overdraft": 0,
  "period": {
    "key": "period:9b1…", "source": "plan_period",
    "starts_at": "2026-12-01T10:00:00+00:00", "ends_at": "2027-01-01T10:00:00+00:00",
    "available": 3500, "used": 2250, "used_percent": 64
  },
  "plan_credits": { "source": "plan_period", "remaining": 750, "expires_at": "2027-01-01T10:00:00+00:00" },
  "other_grants": [
    { "id": "…", "source": "topup", "credits": 500, "remaining": 500, "expires_at": "2027-12-02T09:00:00+00:00" }
  ],
  "onboarding": [
    { "hotel_id": "…", "hotel_name": "Nile View", "remaining": 320, "expires_at": "2027-11-28T08:00:00+00:00" }
  ]
}
```

| Field | Meaning |
| --- | --- |
| `balance` | Credits left for the whole account. May be negative (see above). Onboarding allowances are not included |
| `state` | `available`, `low` (80 % or more of the period used), `exhausted` (0 or below: optional AI has stopped) |
| `overdraft` | What the next credits added repay first |
| `period` | The current plan period, or the trial. `available` = used + left; `null` before the first credits |
| `plan_credits` | What is left of this period's plan (or trial) credits; spent first; expire at period end |
| `other_grants` | Top-ups, upgrade credits and manual grants still usable, soonest expiry first; spent after plan credits |
| `onboarding` | Each hotel's knowledge-indexing allowance (500 credits, 12 months) |

### GET /credits/entries → 200 (paginated)

Query: `filter[kind]` (`grant`, `debit`, `expiry`, `repayment`, `adjustment_grant`, `adjustment_debit`), `filter[feature_code]`, `filter[hotel_id]`, `page`, `per_page` (max 100). Newest first.

```json
{
  "data": [
    { "id": "…", "kind": "debit", "credits": -2, "feature_code": "recommendations_generated",
      "label": "Recommendations generated", "quantity": 1, "hotel_id": "…", "hotel_name": "Nile View",
      "grant": { "id": "…", "source": "plan_period", "expires_at": "…" }, "reason": null,
      "occurred_at": "2026-12-02T09:14:00+00:00" }
  ],
  "meta": { "current_page": 1, "per_page": 15, "total": 142 }
}
```

`credits` is signed: positive adds, negative takes away. A single action that spans two grants appears as two `debit` lines.

### GET /credits/usage → 200

Query: `from`, `to` (dates, optional). Defaults to the current period up to now.

```json
{
  "from": "…", "to": "…", "total": 2250,
  "by_action": [ { "feature_code": "ai_messages", "label": "AI messages", "credits": 1800 } ],
  "by_hotel": [ { "hotel_id": "…", "hotel_name": "Nile View", "credits": 1400 } ],
  "complete": true
}
```

`complete` is `false` when the caller does not reach every hotel of the account; the figures then cover only their hotels.

### GET /topup-packs → 200

`{ "data": [ { "id", "name", "credits", "price_minor", "currency", "validity_months", "status", "created_at" } ] }`. Prices are net of VAT, in minor units.

### POST /subscription/topups

Request: `{ "topup_pack_id": "uuid" }`.

| Case | Result |
| --- | --- |
| Owner, subscription `active`, `grace` (spec 036) or `free` (spec 044), pack published | `201`, body = the order: `kind: "topup"`, `net_minor`, `vat_minor`, `total_minor`, `currency`, `topup: { name, credits, validity_months }`. **No credits yet** |
| Trial, expired, cancelled or billing-suspended subscription | `409`, `body.reason = "subscription_not_active"`: choose a plan first |
| Pack unknown or not published | `422` |
| The same pack already has an unpaid order from the last 10 minutes (a double click or a retry) | `200`, body = that order; no second order |
| Not the owner, or impersonating | `403` |

The order appears in `GET /subscription/orders`. Once it is paid (online, see [payments-api-documentation.md](payments-api-documentation.md), or recorded by a super admin), the pack's credits are added, valid `validity_months` from payment.

On the Free plan, credits pay only for the AI features the plan includes (the concierge by default); the others answer `402 not_in_plan` whatever the balance ([subscriptions-api-documentation.md](subscriptions-api-documentation.md#the-free-plan-spec-044)).

## What changes on other endpoints at 0 credits

| Where | What the client sees |
| --- | --- |
| `POST /ai-advisor/chat` | `402`, `body.reason = "credits_exhausted"`, a message naming credits. **`402` also means `subscription_inactive`** (read-only account): branch on `body.reason` |
| Knowledge documents | `status: "failed"`, `failure_code: "credits_exhausted"`; `POST /knowledge-documents/{id}/reindex` once credits are back |
| Proactive messages | skipped with `reason: "credits_exhausted"` |
| AI activity | refused runs with `reason: "credits_exhausted"` |
| Guest memory extractions | retried the next day, `last_error: "credits_exhausted"` |

## Notices

The owner and every admin of the account get one notice when **80 %** of the period's credits are used, and one when the balance reaches **0**: by email and in the in-app list (see [notifications-api-documentation.md](notifications-api-documentation.md)). They are sent again only after credits are added above the threshold, or in a new period.
