# Research: Super Admin Event Log

## R1: What marks a platform event

**Decision**: A boolean `is_platform` on `event_log`, set only by `EventLogger` when it writes a platform event. The
migration sets it on existing rows whose type starts with `platform.` or `billing.`; only `recordPlatform()` writes those.

**Rationale**: "No hotel on the row" is not a safe test. Shared knowledge changes and a super admin's own preferences
have no hotel either, and `hotel_id` becomes null if a hotel is ever hard-deleted, which would put guest events in
this list. The mark also lets sign-ins keep their existing `user.signed_in` names.

The one-statement update is needed for SC-002 (events recorded before release are found). It changes no recorded
fact. It runs as SQL because the model refuses updates.

**Alternatives considered**:
- Filter by type prefix: no migration, but sign-ins would need new names, and a future type with the wrong prefix would vanish silently.
- A separate table: against the "one record of what happened" rule of spec 050.

## R2: The account of an event

**Decision**: A nullable `hotel_group_id` on `event_log`, with no foreign key, filled by `recordPlatform()` from the subject:

| Subject | Account |
| --- | --- |
| Account | itself |
| Hotel, subscription, order | its `hotel_group_id` |
| User | `User::account(withTrashed: true)`; none for a super admin |
| Plan, plan version, credit rates, top-up pack, exchange rate | none |

Existing rows are not filled in (spec assumption). The name shown is read from the account, deleted ones included:
accounts are only soft-deleted, so it is always there.

**Moving a hotel**: the entry is written after the change, so it is filed under the new account. Its changes show both
accounts' ids. Filtering by the hotel finds its whole history.

**Rationale**: Hotels and users move between accounts and users are hard-deleted, so the account cannot be worked out
later (FR-010).

**Alternatives considered**: Joining through the subject when reading. This gives today's account, not the one at the time.

## R3: Readable names

**Decision**: Give the subjects that lack one an `eventLogName()`, which `EventLogger` already calls:

| Model | Name |
| --- | --- |
| Account, plan, top-up pack | its name |
| Plan version | plan name and version, `Pro v3` |
| Subscription | the account's name |
| Order | total and currency |
| Credit rate set | `v` and its version |
| Exchange rate | its currency |

**Rationale**: Names are stored once in one language, so they hold data, not words. The word "Order" comes from the
record type's label. Account settings entries in the hotel log gain the account's name too, which is harmless.

## R4: Reusing the hotel log

**Decision**:
- Move the filter clauses of `Core\EventLogController::index()` into `EventLogQuery`, used by both controllers. Each controller sets its own starting point: this hotel, or `is_platform`.
- The platform resource extends `EventLogEntryResource`, adds `account`, and keeps the IP address.
- Platform record types go in their own list in `HistorySubjects`. `slugs()` feeds the hotel's filter choices, so adding them there would offer "Plan" to hotels. `slugFor()` reads both lists.
- `EventLogFilters` gets a platform version of its choices.

**Differences from the hotel log**: no AI filters or `ai` block, because no platform event is written by AI. An action
or account with no entries returns an empty list, not an error (spec edge case). Dates are UTC days.

**Alternatives considered**: One endpoint for both. It would mix hotel admin and super admin access in one policy, which constitution IV forbids.

## R5: Access

**Decision**: The routes go at the top level of `routes/superadmin.php`. The file's middleware refuses everyone else,
before validation. An impersonation session acts as the hotel user, so it is refused too. No policy is added, as with
the other cross-account reports. Suspended or read-only accounts play no part.

## R6: Super admin sign-ins

**Decision**: `AuthenticatedSessionController::recordSignIn()` stops skipping super admins. `EventLogger::recordSignIn()`
writes theirs as platform events: `user.signed_in`, `user.signed_out`, `user.sign_in_failed`. The rest stays as it is
for staff: written after the response, no actor on a failure, never the password or code.

**Limits**: An attempt with an unknown email or stopped by the rate limit is not recorded, as for staff. An
impersonation session that ends still records only `platform.impersonation.ended`. One that runs out of time records
no end; its start entry holds `expires_at`.

`SignInsRecordedTest` asserts that super admin sign-ins are not recorded. That test encodes the old rule, so it is
rewritten to the new one. It is not an invariant test.

## R7: Speed

**Decision**: Two partial indexes, `WHERE is_platform`: on `(occurred_at, id)` and `(hotel_group_id, occurred_at, id)`.
Filter choices use a plain `DISTINCT` over platform rows.

**Rationale**: Platform events are a small share of the table, so other filters scan few rows through the first index.
Measured with the existing benchmark command, extended to seed platform rows. Add an index only if a filter misses 2 seconds.
