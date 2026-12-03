# Contract: AI credits, top-ups and notifications (hotel routes)

All routes are under `/api`, behind the tenant stack. Every body is
`{ message, code, body }` from `apiResponse()`. Credits are integers. No response here carries
provider cost, a USD amount, an exchange rate or a credit rate (FR-029, SC-006).

| Method | Path | Who | Middleware beyond the stack | Purpose |
| --- | --- | --- | --- | --- |
| GET | `/credits` | admin of the account | — | Balance, grants, onboarding allowances, period usage |
| GET | `/credits/entries` | admin | — | Ledger history (`GenericIndexRequest`) |
| GET | `/credits/usage` | admin | — | Credits used per AI action and per hotel for a period |
| GET | `/topup-packs` | admin | — | Published top-up packs |
| POST | `/subscription/topups` | **owner** | `not_impersonating` | Buy a pack: creates a `topup` order |
| GET | `/notifications` | any signed-in user | `withoutMiddleware('hotel_choice')` | Own in-app notifications |
| POST | `/notifications/{id}/read` | the notification's user | `not_impersonating`, opts out of `hotel_choice` and `subscription_active` | Mark one read |
| POST | `/notifications/read-all` | any signed-in user | as above | Mark all read |

Employees get `403` on the credit and top-up routes, whatever their staff role (credits are
admin-only and not a `Permission`). "Admin of the account" is any admin of one of the
account's hotels (clarification Q3); what they see per hotel is filtered, below. The owner
reaches every hotel of the account.

## GET /credits → 200

```json
{
  "balance": 1250,
  "state": "available",
  "period": { "key": "…", "starts_at": "2026-12-01T10:00:00Z", "ends_at": "2027-01-01T10:00:00Z",
              "available": 3500, "used": 2250, "used_percent": 64 },
  "plan_credits": { "remaining": 750, "expires_at": "2027-01-01T10:00:00Z", "source": "plan_period" },
  "other_grants": [
    { "id": "…", "source": "topup", "credits": 500, "remaining": 500, "expires_at": "2027-12-02T09:00:00Z" },
    { "id": "…", "source": "upgrade", "credits": 2000, "remaining": 0, "expires_at": "2027-11-20T09:00:00Z" }
  ],
  "overdraft": 0,
  "onboarding": [
    { "hotel_id": "…", "hotel_name": "Nile View", "remaining": 320, "expires_at": "2027-11-28T08:00:00Z" }
  ],
  "alerts": { "eighty_percent_sent": false, "exhausted_sent": false }
}
```

- `state`: `available`, `low` (≥ 80 % used), `exhausted` (balance ≤ 0; optional AI stopped).
- `balance` may be negative after a running action finished (FR-014a); `overdraft` is the
  amount the next grant repays first.
- `plan_credits` is the current plan or trial grant; `null` if none.
- `onboarding` lists only hotels the caller reaches.

## GET /credits/entries → 200 (paginated)

Query: `filter[kind]`, `filter[source]`, `filter[hotel_id]`, `filter[feature_code]`,
`filter[from]`, `filter[to]`, `sort=-occurred_at` (default), `page`, `per_page`.

```json
{ "data": [
  { "id": "…", "kind": "debit", "credits": -2, "feature_code": "recommendations_generated",
    "label": "Recommendations generated", "quantity": 1, "hotel_id": "…", "hotel_name": "Nile View",
    "grant": { "id": "…", "source": "plan_period" }, "occurred_at": "2026-12-02T09:14:00Z" },
  { "id": "…", "kind": "grant", "credits": 500, "source": "topup", "expires_at": "…", "occurred_at": "…" }
], "meta": { "current_page": 1, "per_page": 25, "total": 142 } }
```

Account-level entries (grants, expiries, repayments, adjustments without a hotel) are shown to
every admin. Entries with a `hotel_id` the caller doesn't reach are left out. `rate` and
`credit_rate_set_id` are not shown.

## GET /credits/usage → 200

Query: `period` = `current` (default), a subscription period id, or `from`/`to` dates.

```json
{
  "from": "2026-12-01T10:00:00Z", "to": "2027-01-01T10:00:00Z",
  "total": 2250,
  "by_action": [ { "feature_code": "ai_messages", "label": "AI messages", "quantity": 1800, "credits": 1800 } ],
  "by_hotel":  [ { "hotel_id": "…", "hotel_name": "Nile View", "credits": 1400 } ],
  "complete": true
}
```

`complete` is `false` when the caller doesn't reach every hotel of the account: totals then
cover only their hotels.

## POST /subscription/topups

Request: `{ "topup_pack_id": "uuid" }`.

| Condition | Result |
| --- | --- |
| Owner, subscription `active`, pack `published` | `201`, body = the order (`kind: "topup"`, `net_minor`, `vat_minor`, `total_minor`, `currency`, `topup: { credits, validity_months, name }`). No credits yet |
| Subscription in `trial`, `expired` or `cancelled` | `409`, `body.reason = "subscription_not_active"`, message asks to choose a plan |
| Pack not published or unknown | `422` |
| Not the owner | `403` |
| Impersonation session | `403` (`not_impersonating`) |

When the order is paid (`POST /api/superadmin/orders/{order}/mark-paid` until SPEC-112), a
`topup` grant of `credits`, valid `validity_months` from payment, is added once.

## AI refusals at 0 credits (changed behaviour of existing routes)

- `POST /ai-advisor/chat`: today every `AiRefusedException` answers `503` "temporarily
  unavailable". A `CreditsExhaustedException` now answers `402` with
  `body.reason = "credits_exhausted"` and the message `billing.credits_exhausted`
  ("Your account is out of AI credits. The owner can buy a top-up or change plan."), so the
  client can show the top-up path. The spend ceiling and read-only refusals keep the `503`.
  The admin's message is not stored as a turn.
  **Clients must branch on `body.reason`, not on the status alone**: `402` already means
  `subscription_inactive` (a read-only account's write, spec 034). `credits_exhausted` leads to
  top-up and plan screens; `subscription_inactive` leads to choosing a plan.
- Insight, recommendation and memory jobs end without retry; the refused run shows
  `reason: credits_exhausted` in the AI activity endpoints.
- Knowledge documents: `status: failed`, `failure: credits_exhausted`; `POST
  /knowledge-documents/{id}/reindex` retries.
- Proactive messages: skipped with `skip_reason: credits_exhausted`.
- WhatsApp guests: the fixed reply (at most once per 24 h per guest) and an escalation task.

None of these are new routes; the documentation of each is updated.

## GET /notifications → 200 (paginated)

Query: `filter[unread]=1`, `page`, `per_page`. Newest first.

```json
{ "data": [
  { "id": "…", "type": "credits.threshold", "title": "80 % of your AI credits are used",
    "body": "…", "data": { "threshold": 80, "balance": 700, "account_id": "…" },
    "read_at": null, "created_at": "…" }
], "meta": { "unread_count": 3, "current_page": 1, "per_page": 25, "total": 9 } }
```

`POST /notifications/{id}/read` → `200` with the notification; another user's id → `404`.
`POST /notifications/read-all` → `200`, `body: null`.
