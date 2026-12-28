# Super Admin Billing API Documentation

> **Language (spec 053):** `message` and `errors` follow the `X-Locale` header; codes and data never change. See [localization.md](localization.md).

For the frontend's super admin area: the plan catalogue, each account's subscription and orders, and recording payments (spec 034).

All endpoints sit under `/api/superadmin` and only a super admin can call them. Every write records one `billing.*` platform event with the super admin as actor. Hotels never see these events.

Amounts are integers in the currency's minor unit (piastres for EGP), net of VAT unless named `total_minor`.

The catalogue lists (`/credit-rate-sets`, `/topup-packs`, `/exchange-rates`) are paginated resource collections (`body.data`, `links`, `meta`) and take the usual `page`, `per_page`, `sort` and `filter[column]`. Their single-item responses (create, update, publish) return the same row shape in `body`.

## Catalogue

A **plan** is a product. Its prices live on **versions**: a draft version can be edited, a published one cannot. Editing a published plan means creating a new version and publishing it. Existing subscribers keep the version they bought until you migrate them.

A **credit-rate set** says how many AI credits each action costs. It must be published before a plan version can use it, and is frozen once published.

| Method | Path | Body | Purpose |
| --- | --- | --- | --- |
| GET | `/credit-rate-sets` | | Paginated, newest first: `body.data` of `{ id, version, rates, published_at, created_at }`, with `links` and `meta` |
| POST | `/credit-rate-sets` | `{ rates: { "<code>": credits } }` | New draft set. Codes: the cost-driver meters (`ai_messages`, `ai_insights_generated`, `recommendations_generated`, `embeddings_generated`, `knowledge_pages_read`, `guest_memory_extractions`) and `whatsapp_outbound`. Credits are whole numbers, zero or more |
| PUT | `/credit-rate-sets/{set}` | `{ rates }` | Edit a draft (`422` once published) |
| POST | `/credit-rate-sets/{set}/publish` | | Freeze it |
| GET | `/plans` | | Plans with their current version. A plain Laravel paginator, not a resource collection: `body.data` holds the plan rows (`id`, `code`, `name`, `description`, `status`, `current_version_id`, timestamps, and `current_version` as the version row or `null`), with `current_page`, `last_page`, `per_page`, `total` and the page links beside `data` in `body`; there is no `meta` |
| POST | `/plans` | `{ code, name, description?, currency, included_credits, credit_rate_set_id, price_minor, ai_features?, max_hotels?, max_rooms_per_hotel? }` | New plan with draft version 1 |
| GET | `/plans/{plan}` | | Plan with every version and its subscriber count |
| PUT | `/plans/{plan}` | `{ name?, description?, is_free_fallback? }` | Rename; mark or unmark the Free plan (below) |
| POST | `/plans/{plan}/versions` | any of `{ currency, included_credits, credit_rate_set_id, price_minor, ai_features, max_hotels, max_rooms_per_hotel }` | New draft version; fields left out are copied from the latest version (send `null` to lift a limit) |
| PUT | `/plans/{plan}/versions/{version}` | same | Edit a draft (`422` once published) |
| POST | `/plans/{plan}/versions/{version}/publish` | | Publish; it becomes what new subscribers get |
| POST | `/plans/{plan}/retire` | | Stop offering it. Subscribers keep it |
| POST | `/plans/{plan}/versions/{version}/migrate` | `{ to_version_id }` | Every subscriber of this version moves to the other at its next renewal. Returns `{ count }`. Since spec 044, accounts over the target version's hotel limit or per-hotel room limit are left out (and an account that outgrows the target before its renewal stays on its current version, recorded as `billing.migration_skipped`), and a migration between the Free plan and a paid plan is refused (`422`): move those accounts through a plan change |
| GET, POST | `/topup-packs` | `{ name, credits, price_minor, currency, status? }` | Top-up packs (valid 12 months). Buying them arrives with the credit ledger |
| PUT | `/topup-packs/{pack}` | same, all optional | Edit, publish (`status: published`) or retire |
| GET, POST | `/exchange-rates` | `{ currency, usd_per_unit, effective_from }` | USD per unit of a plan currency, for margin only. One rate per currency per day; the rate for a day is the latest one effective on or before it |

**Price** (spec 045): a plan is a bundle with one `price_minor` per month for the whole account, before VAT, in minor units: an integer ≥ 0, required on create, and 0 on the Free plan (`422` otherwise). The room-count `bands` and the account-wide `max_rooms` are gone; sending either answers `422`, so an old client fails loudly instead of being ignored.

### AI features and limits (spec 044)

Each version also says what it includes:

| Field | Rule |
| --- | --- |
| `ai_features` | Distinct values from `concierge`, `admin_advisor`, `insights`, `recommendations`, `proactive`. Default: all five |
| `max_hotels` | Integer ≥ 1, or `null` for no limit (default) |
| `max_rooms_per_hotel` | Integer ≥ 1 for each hotel (spec 045), or `null` for no limit (default). Renamed from `max_rooms`, which counted the whole account |

`GET /plans/{plan}` shows them on every version, and `is_free_fallback` on the plan.

### The Free plan (spec 044)

One published plan is marked `is_free_fallback: true` (`PUT /plans/{plan}`). An unpaid trial, and a cancelled subscription at its period end, move to it instead of becoming read-only. Marking one plan unmarks any other. The mark is refused (`422`) unless the current version has `price_minor: 0`, and a marked plan cannot get a version with a price (`422`). A Free account moves to its own plan's newest version at its next month, unless it is over that version's limits; marking another plan or retiring this one leaves existing Free accounts where they are. With no plan marked, trials end read-only as before. New trials take the Free plan's `max_hotels` and `max_rooms_per_hotel` as their limits.

Plan changes (owner or super admin) to any version whose limits the account is over answer `422 plan_limit`. Moving a hotel into an account (`PUT /hotels/{hotel}` with `hotel_group_id`) or restoring a deleted one counts the rooms it brings against the per-hotel room limit (`422 plan_limit`, `limit: "rooms"`, with `hotel: { id, name }`); no order is made for the hotel. Every `plan_limit` refusal carries `{ limit, max, current, hotel }`, `hotel` being null for `hotels`; a plan chosen or assigned names the fullest hotel over the limit.

## An account's subscription

| Method | Path | Body | Purpose |
| --- | --- | --- | --- |
| GET | `/accounts/{account}/subscription` | | Full view: the hotel view plus `terms` with `credit_rates`, `plan_version_id`, `migrate_to_plan_version_id`, `trial_hotel_limit`, `trial_room_limit`, `expired_at` |
| POST | `/accounts/{account}/subscription/plan` | `{ plan_version_id, apply?: "now" \| "renewal", activate_without_payment?: bool }` | Assign a plan. From `trial` or `expired`: a pending choice like the owner's (`201`), or active at once with `activate_without_payment` (a manually invoiced deal). On an active subscription: like an owner's change, except `apply: "now"` also applies a cheaper plan immediately, without refund. A version of the **Free plan** moves a `trial`, `expired` or `free` account to Free now, and an active one at its period end; `422 plan_limit` if the account is over its limits |
| PUT | `/accounts/{account}/subscription/custom-terms` | `{ price_minor?, max_hotels?, max_rooms_per_hotel?, included_credits?, reason }` | Negotiated terms for this account only. They apply to every order from now on; orders already made keep their amounts. A field left out keeps the plan's value, and a `null` limit means unlimited. A limit below what the account holds is accepted. A price above 0 on a Free account answers `422`, and `bands` is refused. The owner can no longer change plan self-serve (`409`) |
| DELETE | `/accounts/{account}/subscription/custom-terms` | `{ reason }` | Back to the plan version's terms |
| POST | `/accounts/{account}/subscription/extend-trial` | `{ ends_at, reason }` | Only in `trial`; later than now and than the current end. Reminders are sent again |
| PUT | `/accounts/{account}/subscription/trial-hotel-limit` | `{ limit?, room_limit?, reason }` (at least one of the two) | Hotels a trial account may hold (default: the Free plan's, else 1), and since spec 044 its rooms (`room_limit`, `null` lifts it), now per hotel. Adding a hotel past it answers `422` with `body.reason = "trial_hotel_limit"`; a room, `plan_limit` |

## Orders and payments

| Method | Path | Body | Purpose |
| --- | --- | --- | --- |
| GET | `/accounts/{account}/orders` | | The account's orders with lines (paginated) |
| POST | `/orders/{order}/mark-paid` | `{ reference }` | Record a payment by hand, as method `other` received now. Paying a pending `first_period` order activates the plan. Repeating the same reference changes nothing (`200`); a different reference on a paid order, or a voided order, is `409` |
| POST | `/orders/{order}/payments` | `{ method, reference, received_at, note? }` | Record a payment received outside the gateway (spec 036). `method`: `bank_transfer`, `cash`, `cheque` or `other` (`gateway` is refused); `reference` ≤ 255; `received_at` a date, not in the future; `note` ≤ 1000. `201` with the order and its `payment`; the same reference again `200`, no change; otherwise as `mark-paid`. `received_at` is kept on the payment; the order is paid as of now |
| POST | `/accounts/{account}/orders/adjustments` | `{ reason, voids_order_id }` or `{ reason, net_minor }` | Void an order (an adjustment of the opposite amount), or add a correction with VAT on top. A second void of the same order is `409` |

## Payments and billing standing (spec 036)

Every payment, whoever recorded it, has the same effects: a first order activates the plan, a top-up adds its credits, and paying (or voiding) the last overdue order lifts grace or billing suspension at once. Grace and billing suspension: see [payments-api-documentation.md](payments-api-documentation.md#when-an-order-stays-unpaid).

| Method | Path | Body | Purpose |
| --- | --- | --- | --- |
| GET | `/accounts/{account}/payments` | | Payments, newest first, with `provider`, `payment_attempt_id`, `recorded_by` and `note` (paginated) |
| GET | `/accounts/{account}/payment-attempts` | | Gateway attempts: `trigger` (always `checkout`: only the owner starts a payment), `status` (`pending`, `succeeded`, `failed`, `abandoned`), `failure_reason` (paginated) |
| GET | `/accounts/{account}/gateway-events` | | Provider events matched to the account (paginated) |
| GET | `/gateway-events` | | Every provider event; `filter[status]` = `received`, `processed`, `unmatched`, `mismatch`, `ignored` or `failed`; `filter[type]` = `refunded`, `disputed`, … (paginated) |
| GET | `/gateway-events/{event}` | | One event, with the provider's raw `payload` |
| POST | `/accounts/{account}/subscription/extend-grace` | `{ ends_at, reason }` | A later grace end, for an account in grace (only when a grace period is configured; there is none by default). `422` with `body.reason = "grace_not_active"` unless the account is in grace, or `"grace_end_too_early"` unless `ends_at` is later than now and the current end. Recorded in the event log |
| GET | `/billing/overdue` | | Accounts in `grace` or `billing_suspended`: `account_id`, `account_name`, `state`, `overdue` per currency, `oldest_due_at`, `grace_ends_at`, `billing_suspended_at`, `billing_suspension_ends_at`, `manually_suspended`. `filter[state]`, `filter[currency]` (only accounts owing in it), `sort=oldest_due_at` (default) or `-total` (needs `filter[currency]`: amounts in different currencies are never compared; `422 currency_required` otherwise), `per_page` (≤ 100, default 25). Body `{ data, meta: { current_page, per_page, total } }` |

`GET /accounts/{account}/subscription` adds `online_payment_provider`.

**Alerts**: a second payment of an order already paid (the attempt is kept as `succeeded` with `failure_reason: "duplicate_payment"`: refund it at the provider), a payment whose amount differs from its order (`mismatch`), an event that names no order (`unmatched`), a refund, a dispute and an event that could not be processed are mailed to the platform alert address. A refund or dispute changes nothing by itself: the order stays paid. Record an adjustment or suspend the account by hand if needed.

## AI credits (spec 035)

| Method | Path | Body / query | Purpose |
| --- | --- | --- | --- |
| GET | `/credits/accounts` | `max_balance`, `per_page` | Accounts by credit balance, lowest first: `{ account_id, name, subscription_state, balance, overdraft }` |
| GET | `/accounts/{account}/credits` | | The account's balance, as the hotel `GET /api/credits` shows it, for every hotel |
| GET | `/accounts/{account}/credits/entries` | `kind`, `per_page` (max 100) | The full ledger, newest first, adding `rate`, `credit_rate_set_id`, `meter_event_id`, `actor_id` to each line |
| POST | `/accounts/{account}/credits/adjustments` | `{ credits, reason, expires_at? }` | Add (`credits > 0`, a manual grant, 12 months by default) or remove (`credits < 0`) credits. `reason` is required; removing below zero is `422`. Recorded as `billing.credits_adjusted` with the super admin as actor |
| GET | `/accounts/{account}/credits/reconciliation` | `from`, `to` (at most 92 days) | Meter events against ledger debits per AI action: `metered_quantity`, `expected_credits`, `debited_credits`, `mismatches`; a `mismatches` list (`meter_without_debit`, `amount_mismatch`, `unpriced`, capped at 500 with `truncated`); provider calls per capability from the AI usage logs (counts only); `balance.matches`, the cached balance against a rebuild from the ledger |

A paid `topup` order (see `mark-paid` above) adds its pack's credits once, valid `validity_months` from payment. Voiding a paid top-up takes back the credits it added that are still unspent. A paid top-up counts as revenue in full in the range it was paid in (`GET /ai-cost` margin).

## Account list

`GET /accounts` takes `filter[subscription_state]` (`trial`, `active`, `free`, `grace`, `billing_suspended`, `cancelled`, `expired`) and `filter[plan_id]`. Each account carries `subscription: { state, plan_code, trial_ends_at, has_custom_terms }`.

## Margin

`notes`, `margin_basis`, `margin_unavailable_reason` and each `note` are texts in the request's language: show them, never compare them.

`GET /ai-cost` reads revenue from orders. See [ai-cost-attribution-api-documentation.md](ai-cost-attribution-api-documentation.md#margin).
