# Quickstart: Validating the Booking Lifecycle

## Prerequisites

```bash
docker compose -f .postgres/compose.yaml up -d
php artisan migrate
```

Tests use their own database. Run one test run at a time on this machine.

## Test runs

| After changing | Run |
|---|---|
| Bookings, updates, activities | `php artisan test tests/Feature/Activities --parallel --processes=4` |
| Reservation end, combined message | `php artisan test tests/Feature/Reservations --parallel --processes=4` |
| Concierge tools, request notices, guest email | `php artisan test tests/Feature/Concierge --parallel --processes=4` |
| Settings, notice kinds, recipients | `php artisan test tests/Feature/Core --parallel --processes=4` |
| Admin AI tools | `php artisan test tests/Feature/AiPlatform --parallel --processes=4` |
| Guest matching in import | `php artisan test tests/Feature/ImportExport --parallel --processes=4` |
| Migration, or before a commit | `./vendor/bin/pint`, then `composer test` |

WhatsApp and mail are faked in tests. No test sends a real message.

## Scenarios

| # | Do | Expect |
|---|---|---|
| 1 | Book a catalogue activity in chat with default settings | confirmed, no guest update, `booking.concierge_confirmed` in the app only |
| 1 | The same with `staff_approval`, and a free-text booking in either mode | waiting, places held, answer says staff will confirm, `booking.approval_needed` in app and email |
| 1 | Switch to instant while one waits | it still waits |
| 1 | Instant booking, then the reply fails to send, generation fails after booking, or a guardrail replaces the reply | one `confirmed` update; none for a waiting booking; none when the reply was only repaired |
| 2 | Confirm, decline, move, cancel with window open and an address | one WhatsApp message and one email each |
| 2 | The same with the window closed; then WhatsApp only; then both off | email only; `not_told` with `window_closed`; `not_told` with `channels_off` |
| 2 | Cancel with `reason` and `guest_note` | the note is in both messages, the reason in neither |
| 2 | Change party, notes, value or links; mark attended; import | no update row |
| 2 | Approve a guest's cancellation request | one update, `cancelled_on_request`; no `guest_notice_*` on the task |
| 2 | End a reservation with three bookings, two of one guest and one of a companion | two messages, each guest sees only their own |
| 2 | Move twice, move and move back, confirm then move, move then cancel, all before the job runs | one `moved`; none; one `confirmed` with new details; one `cancelled` |
| 2 | Run the job twice; take over a claim left with WhatsApp at `sending` | one message; no second WhatsApp message, email still sent |
| 2 | Update a booking of an opted-out guest | told |
| 2 | Leave an update unsettled for 15 minutes, then run its send job | `not_told`; nothing sent late |
| 3 | Leave a booking waiting 6 hours; book 4 hours ahead; approve before the reminder | one reminder; one at 2 hours; none |
| 3 | Pass the activity's start without an answer | still pending, still holding places |
| 4 | Deactivate, delete, close dates, change hours, cut capacity | the right bookings and days; nothing changed or sent |
| 4 | Rename an activity that is over capacity by override | no `affected_bookings` |
| 4 | The same without `bookings.view` | the count only |
| 5 | Give an address in chat, then create a reservation for a new guest with that address | saved on the chat guest; the reservation is **not** attached to them |
| 5 | Give an invalid address; give one when one is on file | not saved; refused |
| All | Read or act on another hotel's settings, bookings, updates and notices | nothing visible, nothing sent |

## Concurrency, on two connections

- A move is recorded while the job claims the row: either one message with the final details, or
  two in order. Never none.
- A booking is saved while its activity is closed: listed as affected, or refused.

## Needs the owner's agreement first

`php artisan eval:compare` measures the concierge's new wording and tool. It makes paid model calls.
