# Subscriptions API Documentation

For the frontend's billing screen: an account's plan, trial, orders, and the owner's plan changes (spec 034).

Every account has exactly one subscription from the moment it exists. A new account starts a **14-day trial** with a small AI credit allowance, one hotel and the Free plan's limit of rooms per hotel. The owner chooses a plan; it starts once its **first order is paid**. When a trial ends without a paid plan, the account moves to the **Free plan** (spec 044): it keeps working, with a small monthly AI allowance for the concierge only and no orders. Only when no Free plan is published does the account become **read-only** instead.

All endpoints sit under `/api`, behind the usual hotel route stack.

## Required Headers

```http
X-API-KEY: {your_api_key}
Authorization: Bearer {login_token}
Accept: application/json
Content-Type: application/json
```

## Who can call what

| Caller | View (`GET`) | Change (`POST`, `DELETE`) |
| --- | --- | --- |
| Account owner | Yes | Yes |
| Admin who reaches every hotel of the account | Yes | No (`403`) |
| Admin who reaches only some hotels | No (`403`): orders list every hotel | No |
| Employee, whatever their staff role | No (`403`) | No |
| Super admin impersonating a user | Yes | No (`403`) |

Billing is not a grantable staff permission.

## Money

Amounts are **integers in the currency's minor unit** (piastres for EGP): `150000` is EGP 1,500.00. Catalogue prices are **net of VAT**. Each order adds VAT (14% by default) and stores the rate it used.

Hotels never see credit rates, AI provider cost or exchange rates.

## Endpoints

| Method | Path | Who | Purpose |
| --- | --- | --- | --- |
| GET | `/subscription` | viewers | Current state, trial, plan, period, pending choice, scheduled change |
| GET | `/plans` | viewers | Plans the account can choose, each at its current version (paginated) |
| POST | `/subscription/plan` | owner | Choose a plan, upgrade, schedule a downgrade, or move to Free at the period end |
| DELETE | `/subscription/scheduled-change` | owner | Cancel a scheduled downgrade |
| POST | `/subscription/cancel` | owner | Cancel at the end of the paid period |
| POST | `/subscription/resume` | owner | Undo a cancellation before the period ends |
| GET | `/subscription/orders` | viewers | The account's orders, newest first (paginated, `page`, `per_page`) |
| GET | `/subscription/orders/{order}` | viewers | One order with its lines. Another account's order is `404` |

### GET /subscription → 200

```json
{
  "id": "…",
  "state": "trial",
  "trial": { "ends_at": "2026-12-15T10:00:00+00:00", "days_remaining": 14, "credit_allowance": 200, "hotel_limit": 1, "room_limit": 30 },
  "plan": null,
  "terms": null,
  "current_period": null,
  "pending_choice": null,
  "scheduled_change": null,
  "ai_features": ["concierge", "admin_advisor", "insights", "recommendations", "proactive"],
  "limits": { "hotels": { "max": 1, "current": 1 }, "rooms_per_hotel": { "max": 30, "hotels": [{ "id": "…", "name": "Nile View", "current": 12 }] } },
  "cancel_at_period_end": false,
  "has_custom_terms": false,
  "can_change_plan": true
}
```

| Field | Meaning |
| --- | --- |
| `state` | `trial`, `active`, `free`, `grace`, `billing_suspended`, `cancelled`, `expired`. `grace` and `billing_suspended` arrive with payments; `free` is the Free plan (spec 044) |
| `trial` | Only while `state` is `trial` |
| `plan` | `{ id, code, name, version, is_free }` of the plan in force. `is_free` marks the Free plan |
| `terms` | `{ currency, price_minor, included_credits, ai_features, max_hotels, max_rooms_per_hotel }` (spec 045). `price_minor` is one price per month for the whole account, before VAT, in minor units. `max_hotels` / `max_rooms_per_hotel` `null` means no limit. `bands` and `max_rooms` no longer exist |
| `ai_features` | The AI features the account may use now: every one on a trial, otherwise its plan's. Values: `concierge`, `admin_advisor`, `insights`, `recommendations`, `proactive`. Hide or mark as "upgrade" what is missing |
| `limits` | `{ hotels: { max, current }, rooms_per_hotel: { max, hotels: [{ id, name, current }] } }`: the hotel count, and the rooms of each hotel (ordered by name, hotels with no rooms included) against the one per-hotel limit. `max: null` means no limit. Replaces `limits.rooms` |
| `current_period` | `{ id, starts_at, ends_at, included_credits }` |
| `pending_choice` | A chosen plan waiting for its first order to be paid: `{ plan, order_id, total_minor, currency }` |
| `scheduled_change` | A downgrade that applies at `applies_at` (the period end) |
| `has_custom_terms` | The account has a negotiated deal; plan changes go through us |
| `can_change_plan` | Show the plan picker: the caller is the owner and there are no custom terms |

### GET /plans → 200

Paginated (`page`, `per_page` up to 100). `body.data` is a list of `{ id, code, name, description, version, is_free, currency, included_credits, price_minor, ai_features, max_hotels, max_rooms_per_hotel }`, with the usual `links` and `meta`. The Free plan is listed with `is_free: true` and `price_minor: 0`.

### POST /subscription/plan

Request: `{ "plan_id": "uuid" }`.

| Current state | Result | Code |
| --- | --- | --- |
| `trial`, `expired`, `free` | Records the choice and a `first_period` order. Nothing else changes until the order is paid; a new choice replaces an unpaid one. From `free`, paying ends what is left of the month's Free credits | `201` |
| `active` (or `grace`), the plan's `price_minor` is higher than now | Applies now. An `upgrade` order has one line, the price difference for the rest of the period; the full difference in included credits is added, valid 12 months | `200`, body adds `order` |
| `active` (or `grace`), same or lower price | Scheduled for the end of the period; nothing changes now. At the period end it is checked again: if the account no longer fits, it is dropped, the account renews on its current plan and the owner gets `billing.change_dropped` | `202` |
| `cancelled` | Refused: resume first | `422` |
| `active`, the **Free plan** chosen | Cancels at the end of the paid period and moves to Free then (no refund). `cancel_at_period_end` is `true`, `scheduled_change.plan` is the Free plan. Resuming undoes it | `202` |
| `expired` (nothing overdue), the Free plan chosen | Moves to Free now | `200` |
| `trial`, the Free plan chosen | Refused: Free starts by itself when the trial ends, `body.reason = "free_starts_after_trial"` | `422` |
| `free`, the Free plan chosen | Refused: same plan | `422` |
| Any plan (Free or paid) whose `max_hotels` the account is over, or whose `max_rooms_per_hotel` any hotel is over | Refused, `body: { reason: "plan_limit", limit: "rooms" \| "hotels", max, current, hotel: { id, name } \| null }`. `hotel` is the fullest one over the limit, and null for `hotels` | `422` |
| Same plan version, retired plan, unknown plan, or another currency | Refused | `422` |
| The account has custom terms | Refused, `body.reason = "custom_terms"` | `409` |

"Higher price" compares the two plans' `price_minor`, a custom price included. The number of hotels and rooms does not change the price.

### POST /subscription/cancel and /resume → 200

Cancel works only on `active`; the account keeps full service until the period ends, then becomes `expired`. In `grace` it answers `409` with `body: { reason: "overdue_orders", overdue }`: pay the overdue orders first (spec 036). Resume works only on `cancelled` before the period ends; an order that fell overdue meanwhile makes the account read-only at once (or, if a grace period is configured, starts a full grace). Otherwise `422`.

### GET /subscription/orders/{order} → 200

```json
{
  "id": "…",
  "kind": "period",
  "currency": "EGP",
  "service_from": "2026-12-01T10:00:00+00:00",
  "service_to": "2027-01-01T10:00:00+00:00",
  "lines": [
    {
      "plan_name": "Growth", "plan_version": 1, "from_plan_name": null, "fee_minor": 150000,
      "proration": { "numerator": 1, "denominator": 1 }, "net_minor": 150000
    }
  ],
  "net_minor": 150000, "vat_rate": "0.1400", "vat_minor": 21000, "total_minor": 171000,
  "paid_at": null, "voids_order_id": null, "reason": null,
  "created_at": "…"
}
```

`kind` is `first_period`, `period`, `upgrade`, `hotel_added`, `adjustment` or `topup` (a top-up pack, spec 035: no lines, and a `topup: { name, credits, validity_months }` object; see [credits-api-documentation.md](credits-api-documentation.md)). An adjustment with `voids_order_id` cancels that order (its amounts are negative). An order has one line: the plan's name and version are copied when it is made, and `from_plan_name` is set only on an `upgrade`. `hotel_added` is no longer created; an order of that kind made before can still be listed and paid, with its lines now showing the plan instead of a hotel, a room count and a band.

## The Free plan (spec 044)

A Free account (`state: "free"`) works like any active account: every write keeps working. It differs in four ways:

- **No orders.** A new month starts every month with the plan's monthly credits; nothing falls due, so it never enters grace.
- **AI features.** Only what the plan's `ai_features` lists runs (the concierge by default). Anything else answers `402`:

  ```json
  { "message": "This AI feature is not included in your plan. Choose a paid plan to use it.", "code": 402, "body": { "reason": "not_in_plan", "feature": "admin_advisor" } }
  ```

  From `POST /ai-advisor/chat` (`feature: admin_advisor`), `POST /ai-insights` (`insights`) and `POST /reservation/{reservation}/recommendations` (`recommendations`). The concierge answers guests without offering activities, and no proactive messages go out. An admin asking the advisor on WhatsApp gets a fixed "not included in your plan" reply.
- **Limits.** Adding a room or a hotel past `limits` answers `422` with `body: { reason: "plan_limit", limit: "rooms" | "hotels", max, current, hotel }` (`POST /room`, `POST /hotel-setup`, the super admin's hotel creation). A trial has the same limits; its hotel refusal keeps `reason: "trial_hotel_limit"` and carries the same `limit`, `max`, `current` and `hotel: null`. The room limit is per hotel: a hotel's own rooms are counted, never the account's. A reservation import rejects a reservation that needs a new room past the limit; the others import.
- **Top-ups** can be bought as usual ([credits-api-documentation.md](credits-api-documentation.md)).

Upgrading is a first payment (`POST /subscription/plan` → `201`, then pay the order).

## Read-only accounts

An account is read-only when its subscription is `expired` (a trial or cancellation that ended with no Free plan to move to, over the Free plan's limits, or — for a cancellation — with an overdue order still unpaid), or `billing_suspended` for an unpaid order (spec 036; see [payments-api-documentation.md](payments-api-documentation.md#when-an-order-stays-unpaid)). While read-only, **every write on a hotel route answers `402`**:

```json
{
  "message": "Your subscription has ended. Choose a plan to continue.",
  "code": 402,
  "body": { "reason": "subscription_inactive", "state": "expired" }
}
```

A billing-suspended account answers the same with `"reason": "billing_suspended", "state": "billing_suspended"`.

Reads, exports, `GET /api/user`, logout, `POST /api/subscription/plan`, paying an order and voucher generation keep working. No AI runs: guests messaging on WhatsApp get the fixed "can't answer right now" reply, and no proactive messages go out. Paying the first order of a chosen plan restores everything at once.

## Lifecycle

States: `trial`, `active`, `free` (the Free plan, spec 044), `grace` (an order is overdue; everything works; only when a grace period is configured, none by default), `billing_suspended` (read-only for non-payment), `cancelled`, `expired`. Grace and billing suspension, the `billing` block on `GET /subscription`, and the order fields `due_at`, `overdue`, `payment` and `payment_in_progress` are described in [payments-api-documentation.md](payments-api-documentation.md).

- A trial ends 14 days after the account is created. The owner is emailed 3 days and 1 day before (naming the Free plan when one is published). When it ends the account moves to Free and the owner and admins get the `billing.moved_to_free` notice; with no Free plan, it becomes read-only and the owner gets the "trial ended" email.
- A cancelled subscription moves to Free at its period end. It becomes read-only instead when no Free plan is published, when it is over the Free plan's limits, or while an order is overdue. A cancelled account over the Free plan's limits, with nothing overdue, gets the `billing.free_not_fitting` notice. A trial over the Free plan's limits (possible when it started before a Free plan was marked, or a super admin raised its limits) also ends read-only.
- A paid period lasts one month from the moment of payment, and each later period is a month from that same day (31 January → 28 February → 31 March).
- At each renewal a new `period` order is made: one line at the plan's `price_minor`, whatever the number of hotels and rooms. Before the period starts, a scheduled plan or a version migration is checked against the account's hotels and rooms; one the account has outgrown is dropped (a migration is skipped without a notice).
- A hotel added to an active account mid-period makes no order (it must fit `max_hotels`). A hotel removed mid-period is not refunded.
- A plan chosen before it is paid still starts when its order is paid, even if the account has outgrown its limits meanwhile: rooms already there stay usable and only adding more is refused.
