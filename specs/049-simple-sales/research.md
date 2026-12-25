# Research: Simple Sales

## R1. New table or changed table

- **Decision**: Drop `transactions` and create `sales`, in one new migration.
- **Rationale**: Most columns go, the correction model changes, and there is no production data.
- **Alternatives**: Altering `transactions` keeps a misleading name (it is easily confused with database transactions) and leftovers such as `reverses_transaction_id`.
- **Note**: The migration's `down()` drops `sales` and does not rebuild the old table. Row counts are checked before it runs on any database that may hold data.

## R2. Correcting a mistake

- **Decision**: Void on the same row: `voided_at`, `voided_by_user_id`, `void_reason`. The model refuses every other update and every delete, and refuses a second void.
- **Rationale**: One row per sale. Every total is "where not voided", so a voided payment can no longer count as paid, which was a fault of the reversal rows.
- **Alternatives**: Opposite entries (today) need two rows to be read together everywhere.

## R3. When a booking is Paid

- **Decision**: Derived from an active sale, never stored on the booking. A partial unique index on `booking_id` where `voided_at` is null allows one at most.
- **Rationale**: Nothing can drift, and the database settles two clicks at the same moment.
- **How**: Paying locks the booking with `BookingService::lock()`, checks status, charge model and existing sale, then inserts. Voiding locks the sale only.
- **Alternatives**: A `paid_at` column on bookings must be kept in step with voids.

## R4. Who was in the room

- **Finding**: `RoomAssignmentService::move()` overwrites `stays.room_id`. Matching on the stay's current room, as the old import does, gives sales made before a move to the wrong guest.
- **Decision**: `RoomOccupancy` finds stays whose check-in and check-out contain the moment, then takes the room at that moment: the `from_room` of the first `stay.room_moved` event after it, or the current room if there is none. Exactly one match counts; none or several means no guest.
- **Rationale**: The audit log already records every move with both room numbers and is never pruned. No new table is needed.
- **Limit**: The event stores room numbers, so renumbering a room after a move can leave an older sale without a guest. It cannot give it to the wrong one unless the old number was reused for another room.
- **Alternatives**: A room history table is cleaner but is a change to stays, outside this feature.
- **Performance**: An import loads all stays overlapping the file's period and their moves in two queries.

## R5. Choosing a guest by hand

- **Decision**: `GET /api/sales/stay-options` lists stays present at the chosen time, searched by guest name or room number, under `sales.add`.
- **Rationale**: The existing stays list needs `stays.view` and does not search by room number. This one returns only name and room, and also works for a sale entered later.
- **Rule**: The submitted stay is checked again when saving.

## R6. Reading amounts

- **Decision**: "." is the decimal mark and "," may only group thousands in threes. More than two decimals is an error. The reservation import's strict parser moves to `App\Support\Import\AmountParser` and both use it.
- **Rationale**: "1,200.50" is read as 1,200.50; "1.200,50", "12,50" and "EGP 500" are errors, never another number. A fixed template can state its format, so no choice is needed.

## R7. Reading times

- **Decision**: A spreadsheet date cell, or text as `YYYY-MM-DD HH:MM`, read in the hotel's time zone and stored in UTC. A value with no time is an error; so is a time in the future.
- **Rationale**: Day-first and month-first dates cannot be told apart, so they are not accepted as text. Matching a guest needs a time.
- **Limit**: A date cell at exactly midnight looks like a date without a time; the template formats the column as text to avoid it, and the error message says what to type.
- **Alternatives**: `DateParser` drops the time, so it does not fit.

## R8. Import process

- **Decision**: In the request, not queued: read, check every row, then insert in chunks inside one database transaction. Limits: 5 MB and 5,000 rows.
- **Order for each row**: receipt already imported → skipped; receipt repeated in the file → error; then fields, category, room and booking.
- **Concurrent uploads**: The unique receipt index refuses the second one. It is rolled back and answered with `409`; uploading again is safe.
- **Rationale**: 5,000 rows need a handful of lookups and ten inserts. A queued import would need status, polling and stored files.
- **Usage counting**: One event for the batch, under the stored code `transaction_rows_imported`. Stored codes are permanent; only the label changes, to "Sale rows imported".

## R9. Totals

- **Decision**: A separate `GET /api/sales/summary` with the same filters as the list. Both build on one query method; the summary adds "not voided" and groups by currency and category.
- **Rationale**: List and totals cannot disagree, and changing page does not recalculate totals.
- **Dates**: `from` and `to` are hotel days, turned into a half-open UTC range. Both default to the current month in the hotel's time zone, on the server.

## R10. Switch and permissions

- **Decision**: Rename the switch to `features.sales` / `FEATURE_SALES` and the hotel field to `sales_enabled`. Replace the three `transactions.*` permissions with `sales.view`, `sales.add` and `sales.void`. None is an employee default; the Supervisor preset gets `sales.view`, as it has `transactions.view` today.
- **Rationale**: An old `FEATURE_TRANSACTIONS=true` left on a server cannot switch the new feature on by accident.
- **Existing roles**: A permission no longer in the enum is already ignored when a role is read, so no data change is needed. Test roles are granted the new ones again by hand.

## R11. Governance

- **Decision**: Build with the switch off. Before it is switched on, the owner approves a constitution amendment (MVP Boundary, rule 19) and new wording for decision D11.
- **Rationale**: Rule 19 keeps guest payments and settlement outside the MVP. This feature records sales only, but showing it to hotels is a scope decision.
