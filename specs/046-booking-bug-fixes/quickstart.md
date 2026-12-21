# Quickstart: Validating the Booking Fixes

## Prerequisites

```bash
docker compose -f .postgres/compose.yaml up -d
php artisan migrate
```

Tests use their own database. Run one test run at a time.

## Test runs

| After changing | Run |
|---|---|
| Bookings, activities | `php artisan test tests/Feature/Activities --parallel --processes=4` |
| Reservation, no-show, check-out | `php artisan test tests/Feature/Reservations --parallel --processes=4` |
| Concierge tools | `php artisan test tests/Feature/Concierge --parallel --processes=4` |
| Reminders, outcomes | `php artisan test tests/Feature/Recommendations --parallel --processes=4` |
| Admin AI tools | `php artisan test tests/Feature/AiPlatform --parallel --processes=4` |
| Import, export | `php artisan test tests/Feature/ImportExport --parallel --processes=4` |
| Before a commit | `./vendor/bin/pint`, then `composer test` |

Write each bug's test first and see it fail (SC-001).

## Scenarios

| # | Do | Expect |
|---|---|---|
| B1 | Concierge tool with an unknown `activity_id` and an `item_name`; then only the name of a full activity | no booking either time |
| B2 | Cancel a reservation with two upcoming bookings, one prepaid | one cancelled with its cause, one kept, both listed; the freed places can be booked |
| B2 | Preview, then cancel | the preview wrote nothing and its lists match the result |
| B2 | Check out one of two rooms, then the last one early | nothing changes, then bookings after today are cancelled |
| B2 | Make the reservation change fail | no booking changed |
| B3 | Confirm a booking from a copy loaded before it was cancelled, in both orders, 100 times | always ends cancelled |
| B3 | Cancel a booking while its cancellation request is approved, on two connections | no deadlock |
| B3 | Save a booking while its reservation is being cancelled, on two connections | refused, or cancelled with it |
| B4 | At 17:00, book today 10:00 in a 10:00–12:00 window; at 10:05, book 10:00 as staff and as the Concierge | refused; accepted; refused |
| B5 | Move a booking to an activity with another price and currency | new price, basis, currency and value |
| B6 | $40 per person for 3, then a party of 2; $90 per booking for 3; an included activity | 120, 80; 90; full value |
| B7 | Schedule a reminder, move the booking, run the evaluation and send jobs | old one skipped as `booking_rescheduled`, one sent for the new time |
| B8 | Use another guest's reservation; use one where the guest is a companion | refused; accepted |
| B9 | Mark tomorrow's booking attended; send a future attendance time | refused |
| B10 | Either AI booking tool without `pax` | no booking, asks for the number |

Also cover: another hotel's reservation on the preview route (`404`), and each preview action with
and without its permission (`403`).

Contracts: [tenant API](contracts/tenant-api.md), [AI tools](contracts/ai-tools.md). Fields and
value rules: [data-model.md](data-model.md).

## AI evaluation

`php artisan eval:compare` makes paid model calls. Ask the owner before running it.
