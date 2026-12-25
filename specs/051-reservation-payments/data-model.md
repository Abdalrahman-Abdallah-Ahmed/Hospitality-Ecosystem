# Data Model: Reservation Payments

## `sales` (changed)

| Column | Type | Rule |
| --- | --- | --- |
| `reservation_id` | uuid, null | foreign key to `reservations`, no delete action ([R7](research.md#r7-deleting)) |

- Index `(reservation_id)`.
- Check: `category = 'rooms'` exactly when `reservation_id` is set.
- Check: not both `booking_id` and `reservation_id`.
- `reservation_id` is added to the event log's fields. It cannot be changed after creation, like every other column.

A payment: item "Reservation {code}", category `rooms`, source `reservation`, currency of the
reservation, guest its primary guest, no stay, room or receipt number.

## Enums

- `SaleCategory` gains `rooms`. `typed()` and `list()` give only those a person may choose: `activities`, `food_drinks`, `other`.
- `SaleSource` gains `reservation`.
- `ReservationPaymentStatus` (new): `not_paid`, `partly_paid`, `paid`.

## Reservation (no new column)

- `payments()`: all its sales, newest first. Active ones make up the paid amount.

**Balance** (`ReservationBalance`)

| | Value known (above 0) | Value 0 or null |
| --- | --- | --- |
| Paid | sum of active payments | the same |
| Left | value − paid, never below 0 | none |
| Status | `not_paid` when nothing is paid, `paid` when paid ≥ value, else `partly_paid` | `not_paid`, or `partly_paid` once something is paid |
| Can be paid | not cancelled and left above 0 | not cancelled |

## Rules under the reservation lock

- **Pay**: refuse when cancelled, when nothing is left, or when the amount is above what is left.
- **Edit**: refuse another currency while an active payment exists.
