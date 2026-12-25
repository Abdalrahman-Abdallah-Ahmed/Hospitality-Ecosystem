# Data Model: Hotel Currencies

## `hotels`

| Column | Type | Rule |
| --- | --- | --- |
| `accepted_currencies` | json, not null, default `[]` | real codes, distinct, never the hotel currency (dropped on save) |

## `sales`

| Column | Type | Rule |
| --- | --- | --- |
| `covered_amount` | decimal(12,2), null | above 0 |
| `covered_currency` | string(3), null | the reservation's currency at payment time |

Checks: `covered_amount` and `covered_currency` are set exactly when `reservation_id` is; `covered_amount > 0`.
Both join `$fillable` and the event log fields.

## Rules

| Record | Currency of a new one | Accepted |
| --- | --- | --- |
| Activity | hotel's; again when re-priced | not typed |
| Booking | activity's, else hotel's | not typed |
| Reservation | hotel's by default | `Hotel::currencies()`, or unchanged |
| Hand or imported sale | hotel's by default; a booking code gives the booking's | `Hotel::currencies()` |
| Reservation payment | reservation's by default | `Hotel::currencies()`, or the reservation's |
| Booking payment | booking's | not typed |

**Payment**: same currency as the reservation: `covered_amount = amount`, default what is left.
Different: both amounts required. The limit applies to `covered_amount`.
