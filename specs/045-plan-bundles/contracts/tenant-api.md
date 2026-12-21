# Tenant API changes (spec 045)

No new route. Every field change below is breaking.

## Terms (`GET /api/subscription` → `terms`, and each `GET /api/plans` row)

```json
{ "currency": "EGP", "price_minor": 450000, "included_credits": 5000, "max_hotels": 3, "max_rooms_per_hotel": 100, "ai_features": ["concierge", "admin_advisor", "insights", "recommendations", "proactive"] }
```

`bands` and `max_rooms` are gone. `price_minor` is for the whole account per month, before VAT.

## GET /api/subscription → `limits`

```json
{
  "hotels": { "max": 3, "current": 2 },
  "rooms_per_hotel": {
    "max": 100,
    "hotels": [
      { "id": "…", "name": "Nile View", "current": 42 },
      { "id": "…", "name": "Sea Breeze", "current": 100 }
    ]
  }
}
```

Replaces `limits.rooms`. `max: null` = unlimited. Hotels are ordered by name. `trial.room_limit` is per hotel.

## Limit refusals

`422`, from `POST /api/room`, `POST /api/hotel-setup` and `POST /api/subscription/plan`:

```json
{ "reason": "plan_limit", "limit": "rooms", "max": 30, "current": 45, "hotel": { "id": "…", "name": "Nile View" } }
```

- `limit: "hotels"` has `hotel: null`.
- If several hotels are over, the fullest one is named.
- A trial's hotel refusal keeps `reason: "trial_hotel_limit"` and now carries the same `limit`, `max`, `current` and `hotel: null`.
- A reservation import still rejects only the reservations that need a room past the limit.

## POST /api/subscription/plan

| Case | Result |
| --- | --- |
| Higher price than now | `200`, applies now, one `upgrade` order for the prorated difference |
| Equal or lower price | `202`, applies at the next period if the account still fits |
| The account does not fit | `422 plan_limit` |

## Orders

```json
"lines": [{ "plan_name": "Growth", "plan_version": 1, "from_plan_name": "Starter", "fee_minor": 300000, "proration": { "numerator": 1296000, "denominator": 2592000 }, "net_minor": 150000 }]
```

`hotel_id`, `hotel_name`, `room_count` and `band` are gone. `from_plan_name` is null except on upgrades. No new `hotel_added` order is made; an old one can still appear and be paid.

## Notices (`kind: billing.standing`)

| Type | When | Facts |
| --- | --- | --- |
| `billing.change_dropped` | A scheduled plan no longer fits at the period end | `plan`, `limit`, `max`, `current`, `hotel` |
| `billing.free_not_fitting` | A cancelled account is over the Free plan's limits and becomes read-only | the same |

`hotel` is null for a recipient who cannot reach that hotel.

`billing.moved_to_free` carries `max_rooms_per_hotel` instead of `max_rooms`.
