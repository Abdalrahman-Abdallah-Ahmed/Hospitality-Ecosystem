# Research: Plans as Bundles

## R1. One price on the version

- **Decision**: `plan_versions.price_minor` (monthly, whole account, net of VAT, minor units) replaces the `bands` JSON. `terms.price_minor` replaces `terms.bands` in the subscription's copy.
- **Rationale**: FR-001, FR-002. A plain integer is validated by the request and compared directly; `PlanVersion::bandFor()` and `assertValidBands()` go.
- **Alternatives**: a single open-ended band (keeps the code and the confusion); price per hotel (rejected by the user on 2026-12-19).

## R2. `max_rooms` becomes `max_rooms_per_hotel`

- **Decision**: Rename the column, the terms key and the API field. `trial_room_limit` / `room_limit` keep their names; they now apply per hotel.
- **Rationale**: Spec 044's `max_rooms` counts the whole account. Same name with a new meaning is how a client shows a wrong limit. Spec 044 is unreleased, so the rename is cheap now.
- **Alternatives**: keep `max_rooms` with new semantics (silent break); store both limits (two rules, rejected in the spec).

## R3. How a hotel is checked

- **Decision**: `PlanLimits` stays the only place. It returns one breach shape: `{ limit: 'hotels'|'rooms', max, current, hotel: {id, name}|null }`.
  - `assertCanAddRooms($hotel, $count)` counts that hotel only.
  - `assertCanAddHotel($account, ?Hotel $joining)` checks the hotel count, then the joining hotel's own rooms. It counts them itself, so `HotelAdministration::roomsOf()` goes.
  - `breachOf($account, $version)` backs `assertFits()` and `fits()`. It checks hotels first, then the fullest hotel by one grouped query.
  - `usage()` returns the rooms of each hotel, from the same grouped query.
- **Rationale**: FR-005 to FR-009, FR-015. Every caller already goes through this class.
- **Locking**: the account row lock from spec 044 stays. It is wider than one hotel needs, but it also guards the hotel count and keeps one lock order.
- **Visibility**: a refusal names another hotel only on a plan choice or a hotel move, which only the owner or a super admin can make. Notices go to more people: see [R9](#r9-notices-that-name-the-limit).

## R4. Orders have one plan line

- **Decision**: `order_lines` holds `plan_name`, `plan_version`, `from_plan_name` (upgrades only), `fee_minor`, the proration and `net_minor`. The hotel, room-count and band columns go.
  - First and renewal orders: `fee_minor` = the plan's price, proration 1/1.
  - Upgrade: `fee_minor` = new price − old price, prorated by the seconds left, as today.
- **Rationale**: FR-010, FR-012. Copying the plan's name keeps a line readable after the plan is renamed.
- **Alternatives**: no lines, only the order net (loses the proration shown to the owner).

## R5. No charge for an added hotel

- **Decision**: Remove `Subscriptions::hotelJoined()` and `Orders::forHotelAdded()`. Keep the case `OrderKind::HOTEL_ADDED`, marked as no longer created.
- **Rationale**: FR-011. Orders of that kind may already exist, and an unpaid one must stay readable and payable (FR-013).

## R6. What counts as an upgrade

- **Decision**: `new price_minor > current terms price_minor`, custom price included. Equal or lower waits for the next period. `Orders::costsMore()` goes.
- **Rationale**: FR-012. The room counts no longer change the answer.

## R7. A scheduled plan that no longer fits

- **Decision**: `applyPendingVersion()` checks the fit at the moment it applies a version.
  - **Owner's scheduled paid plan** (FR-012a): dropped, `billing.scheduled_change_dropped` recorded with the breach, notice `change_dropped`; the period starts on the current terms at the current price.
  - **Super admin migration**: skipped the same way and recorded as `billing.migration_skipped`, without a notice, because the owner never asked for it. A scheduled change behind it is then tried.
- **Rationale**: `renew()` and `restartPeriod()` both pass through this method, so both are covered. Spec 044 checks a migration only when it is scheduled, which leaves the same gap.

## R8. Free that no longer fits

- **Decision**: Keep spec 044's rule in `moveToFree()` (read-only, no order). When the cause is a limit and the subscription was cancelled, send the new notice `free_not_fitting` with the breach. Trials keep their existing "trial ended" email.
- **Rationale**: FR-012b. Today that account turns read-only without any notice. A plain cancellation over the limits gets the notice too: the account sees the same result for the same reason. An account that owes an order is not told about limits.

## R9. Notices that name the limit

- **Decision**: Two `BillingNoticeKind` cases, `CHANGE_DROPPED` and `FREE_NOT_FITTING`, sent through `BillingStandingNotification::toAccount()`. The body is built from the breach, with one sentence for hotels and one for rooms that names the hotel. English and Arabic.
- **Who sees the hotel**: these notices reach every admin of any hotel in the account. `toMail()` and `toArray()` drop the hotel for a recipient whose `accessibleHotelIds()` does not include it (`null` means every hotel), and use a sentence without the name and count.
- **Rationale**: Same recipients, channels and mandatory email as the other billing-standing notices, without showing an admin a hotel they cannot open (constitution III).

## R10. Custom terms

- **Decision**: `price_minor`, `max_hotels`, `max_rooms_per_hotel` and `included_credits`, all optional. A key left out keeps the plan's value; an explicit `null` limit means unlimited. A price above 0 is refused on a Free account. Lowering a limit below what the account holds is allowed.
- **Rationale**: FR-004, FR-009. A Free account never gets an order, so a price there would never be charged. `snapshot()` must test the key's presence, not `??`, or an unlimited custom limit would fall back to the plan's.

## R11. Existing rows are converted in place

- **Decision**: The one migration converts what is there, in SQL:
  - `plan_versions.price_minor` = the fee of the first band.
  - `terms` and `pending_terms` of `subscriptions`, and `terms` of `subscription_periods`: add `price_minor` (first band) and `plan_name`, rename `max_rooms` to `max_rooms_per_hotel`, drop `bands`.
  - `order_lines`: every line stays, with its fee, proration and net. `plan_name` and `plan_version` come from the order's period, else the pending choice it belongs to, else the subscription's plan.
- **Rationale**: `.github/workflows/deploy.yml` pulls the new code and then runs `migrate --force` on every push to `main`. A migration that refuses to run would leave new code on old tables. Converting also keeps the development data.
- **Accepted loss**: hotel name, room count and band disappear from old order lines. An account of several hotels pays one price from its next period.
- **Alternatives**: `migrate:fresh` (erases data, impossible in the deploy workflow); refusing to run (breaks the deploy).

## R12. Payment after the account outgrew its choice

- **Decision**: `activate()` keeps starting a paid pending choice without checking the limits.
- **Rationale**: The money has been received. Rooms already there stay usable and `PlanLimits` refuses new ones.
