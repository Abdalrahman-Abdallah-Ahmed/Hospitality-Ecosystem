# Research: Reservation Payments

## R1. Where a payment lives

- **Decision**: In `sales`, with a new `reservation_id`. No separate payments table.
- **Rationale**: Totals, void, history, permissions and the switch already work on sales. One amount received is one sale, so Rooms income and the reservation's balance cannot disagree.
- **Alternatives**: A `reservation_payments` table would need its own void and would have to be copied into sales.

## R2. The balance

- **Decision**: Worked out on read: paid is the sum of the reservation's active sales, left is the value minus paid, never below 0. A small class, `ReservationBalance`, holds the rule. The service and the resource both use it.
- **Rationale**: Edits to the value and voids need no extra work, and nothing can drift.
- **Money**: Compared as whole cents, not floats.
- **No value**: `reservation_value` defaults to 0, so 0 and null both mean "not known": nothing is pre-filled, there is no limit, and it is never Paid.

## R3. Two people paying at once

- **Decision**: `payReservation()` locks the reservation row, reads the payments, checks and inserts in one transaction.
- **Rationale**: A unique index cannot express "not more than what is left". `ReservationCreator::update()` already takes the same row lock, so a payment and a change of value, currency or status are decided one after the other.
- **Lock order**: Only the reservation row is locked, which is the first lock in the project's order (reservation, activity, booking). `ReservationLock` is not used, because it also locks rooms and stays, which a payment does not touch.
- **Voiding** needs no reservation lock: it can only raise what is left.

## R4. Which statuses can be paid

- **Decision**: All but `cancelled`. Checked under the lock.
- **Rationale**: Deposits arrive while pending; fees are taken after a no-show; late payments arrive after check-out. A deposit on a reservation cancelled later stays, as in spec 049.

## R5. Currency

- **Decision**: A payment always uses the reservation's currency. `ReservationCreator::update()` refuses another currency while an active payment exists, right after it takes its lock.
- **Rationale**: It is the only writer behind the staff form and the Admin AI. A balance across two currencies has no meaning.
- **While sales are off** the guard does nothing visible: without payments it never refuses.

## R6. Rooms only from a reservation

- **Decision**: The add form's request and the import refuse `rooms` with a message pointing to the reservation. A database check ties the category to the link: a sale is `rooms` exactly when it has a reservation.
- **Rationale**: The owner chose it, so no room payment is counted twice. `SaleCategory::list()`, used by the import's messages and template, leaves it out; the list filter accepts it.

## R7. Deleting

- **Decision**: The foreign key has no delete action (`NO ACTION`). Reservations are only soft deleted, and the sale still shows a deleted reservation's code.
- **Rationale**: `SET NULL` would break the check in R6. Unlike `RESTRICT`, `NO ACTION` still lets the removal of a whole hotel cascade to both tables.

## R8. Loading

- **Decision**: The list and every reservation answer load the paid sum with one `withSum` subquery, only while sales are on. The payments themselves are loaded on the detail only, and only for users with `sales.view`.
- **Rationale**: `ReservationResource` is nested in stays, tasks, rooms and recommendations. Without the loaded sum it leaves the balance out, so those lists cost nothing more.

## R9. Guest of a payment

- **Decision**: `Reservation::primaryGuest()` at the time of payment. No stay or room is stored.
- **Rationale**: A reservation can have several rooms, and a deposit comes before any stay. The sale shows the reservation's code instead.
- **Note (2026-12-26)**: The API now also shows the reservation's current rooms, as `reservation.rooms` on
  the sale. They are read from the reservation's lines when the answer is built; still no room or stay is
  stored on the sale, and `room` keeps its meaning (the room at the time of sale).
