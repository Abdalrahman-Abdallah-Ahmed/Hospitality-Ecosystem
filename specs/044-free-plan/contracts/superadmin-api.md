# Super admin API changes (spec 044)

## Plan versions (`POST /api/superadmin/plans`, `POST /plans/{plan}/versions`, `PUT /plans/{plan}/versions/{version}`)

New fields, all optional (copied from the latest version when omitted):

| Field | Rule |
| --- | --- |
| `ai_features` | array of `concierge`, `admin_advisor`, `insights`, `recommendations`, `proactive`, distinct |
| `max_hotels` | integer ≥ 1 or null |
| `max_rooms` | integer ≥ 1 or null |

## Free fallback (`PUT /api/superadmin/plans/{plan}`)

`is_free_fallback: true|false`. `422` unless every band fee of the plan's current version is 0.
Setting it on one plan clears it on any other in the same transaction.

## Trial limits (`PUT /api/superadmin/accounts/{account}/subscription/trial-hotel-limit`)

Accepts `room_limit` (integer ≥ 1 or null) next to the hotel limit, with `reason`.

## Accounts and dashboard

`state` filter and counts include `free`. Subscription resources show `ai_features` and limits.
