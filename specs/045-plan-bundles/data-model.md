# Data Model: Plans as Bundles

One migration: `2026_12_21_000001_reshape_plans_as_bundles.php`. No new table. Existing rows are converted in place: see [R11](research.md#r11-existing-rows-are-converted-in-place).

## plan_versions

| Column | Change | Rule |
| --- | --- | --- |
| `bands` | dropped | |
| `price_minor` | new, bigint, not null | Integer ≥ 0. Monthly, whole account, net of VAT. Must be 0 on the Free plan |
| `max_rooms` | renamed `max_rooms_per_hotel` | Integer ≥ 1, or null for unlimited |
| `max_hotels` | unchanged | Integer ≥ 1, or null for unlimited |

## subscriptions and subscription_periods

- `terms` and `pending_terms`: `bands` → `price_minor`, `max_rooms` → `max_rooms_per_hotel`, and a new `plan_name` for the order line (internal: hotels do not see it in `terms`).
- `trial_room_limit`: unchanged column, now per hotel.

`Subscription::maxRooms()` becomes `maxRoomsPerHotel()`.

## order_lines

| Column | Change | Notes |
| --- | --- | --- |
| `hotel_id`, `hotel_name`, `room_count`, `band_min_rooms`, `band_max_rooms` | dropped | |
| `plan_name` | new, string | Copied when the order is made |
| `plan_version` | new, unsigned int | |
| `from_plan_name` | new, string, nullable | Upgrades only |
| `fee_minor` | unchanged | The monthly price, or the price difference on an upgrade |
| `proration_numerator`, `proration_denominator`, `net_minor` | unchanged | |

Top-ups and adjustments still have no lines.

## Enums

- `OrderKind`: unchanged. `HOTEL_ADDED` stays for orders already made; nothing creates it any more.
- `BillingNoticeKind`: `CHANGE_DROPPED = 'change_dropped'`, `FREE_NOT_FITTING = 'free_not_fitting'`.

## Breach

```text
{ limit: 'hotels' | 'rooms', max: int, current: int, hotel: { id, name } | null }
```

`hotel` is set for `rooms` and null for `hotels`.

## At a period end

```text
active/grace ─ scheduled paid plan fits ─────────▶ new period on that plan
active/grace ─ scheduled paid plan does not fit ─▶ new period on the current plan + change_dropped
cancelled ──── Free fits, nothing overdue ───────▶ free
cancelled ──── over Free's limits ───────────────▶ expired + free_not_fitting, no order
```

## Platform events

- `billing.scheduled_change_dropped`: `plan_version_id`, `limit`, `max`, `current`, `hotel_id`
- `billing.migration_skipped`: the same fields

## Seeded plans

Only on a database with no plan yet. An existing one keeps its converted plans, without limits, until a super admin changes them.

| Code | Price (EGP) | Hotels | Rooms per hotel | Credits | AI features |
| --- | --- | --- | --- | --- | --- |
| `free` (fallback) | 0 | 1 | 30 | 100 | concierge |
| `starter` | 1,500 | 1 | 50 | 1,000 | all |
| `growth` | 4,500 | 3 | 100 | 5,000 | all |
| `enterprise` | 7,500 | unlimited | unlimited | 15,000 | all |
