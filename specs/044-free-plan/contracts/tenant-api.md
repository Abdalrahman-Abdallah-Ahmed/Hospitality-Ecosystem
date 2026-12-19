# Tenant API changes (spec 044)

No new route. All responses use `{ message, code, body }`.

## GET /api/subscription

`body.state` may be `free`. New fields:

```json
{
  "state": "free",
  "plan": { "code": "free", "name": "Free", "is_free": true },
  "ai_features": ["concierge"],
  "limits": { "hotels": { "max": 1, "current": 1 }, "rooms": { "max": 30, "current": 22 } }
}
```

On trial, `limits` comes from the trial limits; `null` max = no limit.

## GET /api/plans

Each plan gains `is_free`, `ai_features`, `max_hotels`, `max_rooms`.

## POST /api/subscription/plan

| From state | Plan chosen | Result |
| --- | --- | --- |
| `free` | paid | `201`, first order created (as from trial) |
| `active` | Free | `202`, cancel at period end; moves to Free then. `422 plan_limit` if over Free's limits |
| `trial` | Free | `422 free_starts_after_trial` |
| `free` | Free | `422 same_plan` |

## AI refusals

`402 { "reason": "not_in_plan", "feature": "admin_advisor" }` from:
`POST /api/ai-advisor/chat`,
`POST /api/ai-insights`, `POST /api/reservation/{reservation}/recommendations`.

## Limit refusals

`422 { "reason": "plan_limit", "limit": "rooms", "max": 30, "current": 30 }` from room creation
(`POST /api/room`), setup apply (`POST /api/hotel-setup`), and the super admin's hotel creation (`limit: "hotels"`).
Trial hotel refusals keep `reason: trial_hotel_limit`. Import rows past the room limit fail with
row error `plan_limit`.

## POST /api/subscription/topups

Allowed in `free`.

## Notifications

New `billing.standing` notice `moved_to_free`.
