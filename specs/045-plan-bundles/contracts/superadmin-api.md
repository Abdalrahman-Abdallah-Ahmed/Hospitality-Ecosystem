# Super admin API changes (spec 045)

No new route.

## Plan versions

`POST /plans`, `POST /plans/{plan}/versions`, `PUT /plans/{plan}/versions/{version}`

| Field | Rule |
| --- | --- |
| `price_minor` | Integer ≥ 0. Required on create. Must be 0 on the Free plan (`422`) |
| `max_hotels` | Integer ≥ 1, or null for unlimited |
| `max_rooms_per_hotel` | Integer ≥ 1, or null for unlimited |
| `bands`, `max_rooms` | `prohibited` (`422`), so an old client fails loudly instead of being ignored |

## Custom terms

`PUT /accounts/{account}/subscription/custom-terms`

```json
{ "price_minor": 600000, "max_hotels": 5, "max_rooms_per_hotel": null, "included_credits": 8000, "reason": "Group deal" }
```

All but `reason` are optional: a field left out keeps the plan's value, and a `null` limit means unlimited. `bands` is prohibited. A price above 0 on a Free account is `422`.

## Other

- `PUT …/subscription/trial-hotel-limit`: `room_limit` is now per hotel.
- `POST /accounts/{account}/hotels` and a hotel move: the joining hotel is checked against the rooms-per-hotel limit (`422 plan_limit`, naming it). No order is created.
- `POST …/versions/{version}/migrate`: skips accounts that do not fit. An account that outgrows the target before its renewal stays on its current version.
