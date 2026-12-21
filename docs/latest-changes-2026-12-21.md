# Latest changes — 2026-12-21

## Plans are bundles (spec 045)

A plan is now one monthly price for the whole account, up to N hotels, up to M rooms **per hotel**, X AI credits and a list of AI features. The room-count bands, the per-hotel fee and the account-wide room limit are gone. Details: [subscriptions-api-documentation.md](subscriptions-api-documentation.md) and [superadmin-billing-api-documentation.md](superadmin-billing-api-documentation.md).

Existing data is converted by the migration: a plan's price is its first band's fee, subscriptions keep their terms under the new names, and no order amount changes. Plans converted this way have no hotel or room limit until a super admin sets one.

### Breaking: field changes

| Where | Before | Now |
| --- | --- | --- |
| `GET /api/plans`, `GET /api/subscription` → `terms` | `bands: [{ min_rooms, max_rooms, fee_minor }]`, `max_rooms` | `price_minor` (whole account, per month, before VAT), `max_rooms_per_hotel` |
| `GET /api/subscription` → `limits` | `rooms: { max, current }` across the account | `rooms_per_hotel: { max, hotels: [{ id, name, current }] }`, hotels ordered by name; `hotels: { max, current }` is unchanged |
| `trial.room_limit` | rooms in the account | rooms in each hotel |
| Order `lines[]` | `hotel_id`, `hotel_name`, `room_count`, `band` | `plan_name`, `plan_version`, `from_plan_name` (upgrades only); `fee_minor`, `proration`, `net_minor` as before. An order now has one line |
| Order `kind` | `hotel_added` made when a hotel joined | Never made again: adding a hotel is free within the plan's hotel limit. An old `hotel_added` order can still appear and be paid |
| `422 plan_limit` | `{ reason, limit, max, current }` | adds `hotel: { id, name }` (the fullest hotel over a rooms limit) or `hotel: null` (for `hotels`). A trial's `trial_hotel_limit` refusal carries the same fields |
| Plan list copy | "Your plan allows up to {max} rooms" | The limit is per hotel: show the hotel named in `body.hotel` |

### Upgrades and scheduled changes

- An upgrade is a plan with a higher `price_minor`: one `upgrade` order for the prorated price difference, `from_plan_name` set. Equal or lower waits for the next period.
- A scheduled plan, and a super admin's version migration, are checked again when the period ends. A scheduled plan the account has outgrown is dropped: the account renews on its current plan and the owner gets `billing.change_dropped`. A migration is skipped without a notice.
- A cancelled account that is over the Free plan's limits becomes read-only (no order) and the owner gets `billing.free_not_fitting`.

### New notices

`billing.change_dropped` and `billing.free_not_fitting` (kind `billing.standing`), with `plan`, `limit`, `max`, `current` and `hotel: { id, name }`. For an admin who cannot open that hotel, `hotel` is `null`, `current` is absent and the text does not name it. `billing.moved_to_free` carries `max_rooms_per_hotel` instead of `max_rooms`.

### Super admin

- `POST /api/superadmin/plans` and the version routes take `price_minor` (required on create, `0` on the Free plan) and `max_rooms_per_hotel`. `bands` and `max_rooms` answer `422`.
- `PUT /api/superadmin/accounts/{account}/subscription/custom-terms` takes `price_minor`, `max_hotels`, `max_rooms_per_hotel` and `included_credits`, all optional: a field left out keeps the plan's value, a `null` limit is unlimited. `bands` answers `422`; a price above 0 on a Free account answers `422`.
- Moving a hotel into an account, or restoring one, is checked against the per-hotel room limit (`422 plan_limit`, naming the hotel). No order is made.
- `trial-hotel-limit`: `room_limit` is now per hotel.

## Activity booking fixes (spec 046)

Ten booking bugs fixed. Details: [booking-entity-documentation.md](booking-entity-documentation.md), [activity-api-documentation.md](activity-api-documentation.md) and [reservations-api-documentation.md](reservations-api-documentation.md#activity-bookings-of-a-reservation-2026-12-21).

### Breaking: changed behaviour

| Where | Before | Now |
| --- | --- | --- |
| Cancelling, no-showing, deleting or early check-out of a reservation | its activity bookings stayed active | upcoming ones are cancelled with it; `prepaid` ones are kept for staff to decide |
| `expected_value` of a booking | the activity's price, whatever the party | price × `pax` for a `per_person` activity, the price for a `per_booking` one |
| `POST /api/booking/{id}/status` → `realised_at` without an offset | read as UTC | read as hotel time |
| `DELETE /api/reservation/{id}` → `body` | `null` | `{ activity_bookings }` |
| `GET /api/activity/{id}/availability`, today | bookable all day | `past: true`, `reason: "past_time"` once its last window has ended |

New `422` refusals on bookings: a start time that has passed (`unavailable.reason: "past_time"`, not overridable; staff may still enter one while its window is open), attended or no-show before the booking's date, an attendance time in the future or before the booking's date, a reservation or stay the guest is not part of, and a cancelled or no-show reservation.

### What the frontend adds

- **Activity form**: `price_basis` (`per_person` by default, or `per_booking`), shown next to every price. Existing activities are `per_person`: review the ones priced for a whole group.
- **Booking form**: leave `expected_value` out unless staff type an amount. `PATCH` now takes `expected_value`; `null` returns to the calculated one. New fields: `unit_price`, `price_basis`, `value_entered`, `cancellation_cause`.
- **Before cancelling, no-showing, checking out or deleting a reservation**: `GET /api/reservation/{id}/activity-bookings/impact?action=…` lists what will be cancelled and what is kept. Optional.
- **After it**: show `activity_bookings` from the answer (`cancelled`, `kept_prepaid`, `needs_attention`). It also comes with an undone no-show and with new reservation dates.
- **Proactive messages**: new `reason` `booking_rescheduled`.
- **Activity export**: new column "Price Basis" after "Price".
