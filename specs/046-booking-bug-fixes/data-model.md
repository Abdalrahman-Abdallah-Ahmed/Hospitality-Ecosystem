# Data Model: Activity Booking Bug Fixes

One new migration: `2026_12_22_000001_add_price_basis_and_booking_value_fields.php`. It only adds
columns and indexes, so it is safe on a database with data. No shipped migration changes.

## activities

| Column | Type | Rule |
|---|---|---|
| `price_basis` | string, not null, default `per_person` | check: `per_person` or `per_booking` |

Fillable, cast to `App\Enums\PriceBasis`, audited, and validated on create and update.

## bookings

| Column | Type | Meaning |
|---|---|---|
| `unit_price` | decimal(12,2), null | the activity's price when booked; null for free text and older rows |
| `price_basis` | string, null | the basis when booked; same check as above |
| `value_entered` | boolean, not null, default false | a person typed `expected_value` |
| `cancellation_cause` | string, null | why the system cancelled it; null when a person did |

None is fillable: `BookingService` writes them. All are audited. `expected_value` keeps its column
and meaning.

Two indexes are added for finding a reservation's bookings: `bookings(stay_id)` and
`stays(reservation_id)`.

### Value rule

    value_entered            → expected_value as typed
    price_basis per_person   → unit_price × pax
    price_basis per_booking  → unit_price
    no unit_price            → null for free text

| Edit | unit_price, basis, currency | expected_value |
|---|---|---|
| Date, time, notes, links | kept | kept |
| Party | kept | recalculated, unless entered |
| Activity | from the new activity | recalculated; `value_entered` becomes false |
| `expected_value` sent | as above | as typed; `value_entered` becomes true |
| `expected_value` sent as null, catalogue booking | as above | recalculated; `value_entered` becomes false |
| Catalogue to free text | cleared; currency kept | kept; `value_entered` becomes true |

## Status changes

The allowed moves do not change. Two conditions are new:

| Move | New condition |
|---|---|
| to realised | booking date is today or earlier in hotel time; attendance time not in the future and not before the booking date |
| to no-show | booking date is today or earlier in hotel time |

Every move is decided on the locked row.

## Enums

| Enum | Change |
|---|---|
| `PriceBasis` (new) | `per_person`, `per_booking` |
| `BookingEndCause` (new) | `reservation_cancelled`, `reservation_no_show`, `early_check_out`, `reservation_deleted` |
| `ActivityUnavailableReason` | add `past_time`, not overridable |
| `ProactiveSkipReason` | add `booking_rescheduled`, does not defer |

## proactive_messages

No schema change. For booking reminders `event_key` becomes `booking:{id}:{start as Unix time}`,
at most 55 characters of the 100 allowed.

## recommendation_outcomes

No schema change. `expected_value` and `currency` of the `booked` outcome follow the booking.
