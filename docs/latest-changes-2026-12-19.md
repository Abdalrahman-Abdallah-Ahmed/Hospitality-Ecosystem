# Latest changes — 2026-12-19

## The Free plan (spec 044)

When a trial ends without a paid plan, the account now moves to the **Free plan** instead of becoming read-only. Free keeps the whole operational platform (rooms, reservations, check-ins, housekeeping, tasks, activities), gives the AI concierge a small monthly credit allowance, and leaves out the AI advisor, insights, recommendations and proactive messages. It never has an order or an amount due. A cancelled paid plan also drops to Free at its period end. Details: [subscriptions-api-documentation.md](subscriptions-api-documentation.md#the-free-plan-spec-044).

### Breaking: a new subscription state

`state` can now be **`free`**. Treat it like `active` for everything except billing: no orders fall due, and the plan picker offers paid plans as a first payment (as on a trial).

A trial that ends now usually becomes `free`, not `expired`. `expired` (read-only) still happens when no Free plan is published, when the account is over the Free plan's limits, or when a cancelled account still has an overdue order.

### New fields

| Where | Field | Use |
| --- | --- | --- |
| `GET /api/subscription` | `ai_features` | The AI features the account may use now. Hide the advisor, insights, recommendation buttons and proactive settings that are missing, or show them as "upgrade" |
| `GET /api/subscription` | `limits` | `{ hotels: { max, current }, rooms: { max, current } }`; `max: null` = no limit. Show "22 of 30 rooms" on Free and trials |
| `GET /api/subscription` | `trial.room_limit` | A trial's room limit (the Free plan's) |
| `GET /api/subscription` | `plan.is_free`, `terms.ai_features`, `terms.max_hotels`, `terms.max_rooms` | The plan in force |
| `GET /api/plans` | `is_free`, `ai_features`, `max_hotels`, `max_rooms` | Build the comparison table. The Free plan has `is_free: true` and fees of 0 |

### New refusals

| Answer | When | Show |
| --- | --- | --- |
| `402 { reason: "not_in_plan", feature }` | `POST /api/ai-advisor/chat`, `POST /api/ai-insights`, `POST /api/reservation/{id}/recommendations` on a plan without that feature | An upgrade prompt. Do not retry |
| `422 { reason: "plan_limit", limit: "rooms" \| "hotels", max, current }` | Adding a room (`POST /api/room`, `POST /api/hotel-setup`) past the limit; choosing any plan (Free or paid) whose limits the account is over | "Your plan allows up to {max} rooms" + upgrade |
| `422 { reason: "free_starts_after_trial" }` | Choosing the Free plan during the trial | Explain that Free starts by itself |

A reservation import now rejects a reservation that needs a new room past the limit (row outcome `invalid`, with the reason); the others import.

### Plan picker

| Current state | Choosing a paid plan | Choosing Free |
| --- | --- | --- |
| `trial` | `201`, pay the first order | `422 free_starts_after_trial` |
| `free` | `201`, pay the first order; the paid plan starts at payment | `422` (same plan) |
| `active` | as before | `202`: moves to Free at the end of the paid period (`cancel_at_period_end: true`, `scheduled_change.plan.is_free: true`). **Resume** undoes it |
| `expired` | `201` as before | `200`: moves to Free now (if nothing is overdue) |

### Notices

- New `billing.moved_to_free` in the inbox (kind `billing.standing`), to the owner and admins, with `included_credits`, `ai_features`, `max_hotels`, `max_rooms`.
- `billing.trial_ending` reminders now say the account will move to Free; `data.moves_to_free` is `true` when it will.

### Super admin

- Plan versions take `ai_features`, `max_hotels`, `max_rooms`; `PUT /api/superadmin/plans/{plan}` takes `is_free_fallback` (one plan, zero-priced). See [superadmin-billing-api-documentation.md](superadmin-billing-api-documentation.md#the-free-plan-spec-044).
- `PUT /api/superadmin/accounts/{account}/subscription/trial-hotel-limit` also takes `room_limit`.
- `GET /api/superadmin/accounts?filter[subscription_state]=free`.
- Dashboard counts add accounts per subscription state and `upgraded_from_free`. See [superadmin-dashboard-api-documentation.md](superadmin-dashboard-api-documentation.md).
