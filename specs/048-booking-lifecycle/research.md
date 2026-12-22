# Research: Booking Lifecycle

Decisions from reading the code on main at `c6a7465`. No open question remains.

## R1. Confirmation mode

**Decision**: `BookingService::create()` accepts a `from_concierge` flag, set only by
`CreateBookingTool`. The service reads the hotel's mode and sets the status itself: a catalogue
booking in instant mode is saved `confirmed` with `confirmed_at`; anything else is saved
`pending` with `approval_requested_at`. The tool stops passing a status and words its answer from
the saved booking. An automatic confirmation also records `booking.auto_confirmed`.

**Rationale**: `BookingService` is the only writer of bookings, and availability is checked under
the activity's lock in the same transaction, so "free places" and "confirmed" cannot disagree.

**Alternatives considered**: calling `confirm()` from the tool afterwards leaves a gap in which the
booking is pending, and would send the guest a message. Deciding in the tool lets the model's
wrapper decide a business rule.

**When the reply never reaches the guest**: the concierge's reply counts as the confirmation, but
it can fail to send, or be replaced by a fixed text when generation fails or a guardrail refuses
it. `ProcessInboundWhatsAppMessageJob` knows both cases, so it then calls
`BookingUpdates::replyLost(guest, since, until)`, from the turn's `generation_started_at` to the start of the guest's next turn. That records a
`confirmed` update for each booking the concierge confirmed for this guest since then that has no
update yet (`bookings.auto_confirmed_at`), so repeating it sends nothing. Three places call it:

- `replyFor()` returns a fixed reply although the turn had started;
- the agent reports that its reply was replaced (`handOver()` sets a flag; a repaired reply does
  not, because it is still an answer);
- the job's `failed()`: the reply was never sent.

If WhatsApp did accept a reply whose answer was lost, the guest can read the confirmation twice.
That is better than not at all. A waiting booking gets nothing extra: staff's answer will tell them.

**Consequence**: activity reminders go only to confirmed bookings, so instant confirmation makes
more bookings eligible for them. Their rules do not change.

## R2. What "waiting" means

**Decision**: a booking is waiting when it is `pending` and `approval_requested_at` is set. No new
status. Cancelling a waiting booking is a decline.

**Rationale**: desk bookings are also created `pending`, and `channel` cannot tell them apart
because staff may send `channel: whatsapp`. A new status would touch every place that lists live
and capacity-holding statuses for no gain.

**Alternatives considered**: deriving it from `channel`, `origin` and `created_by_user_id`
(fragile); a `declined` status (reports, exports and reservation rules all read `cancelled`).

Bookings made before this feature are not marked. There is no production data.

## R3. Record of what the guest was told

**Decision**: a new table `booking_updates`, one row per booking per change, written by a new
service `App\Services\Bookings\BookingUpdates` inside the transaction that changes the booking,
with the booking's lock held. A `batch_id` groups the rows sent as one message. The booking shows
its newest row that is not `superseded`.

**Rationale**: the row is saved with the change or not at all, so a change can never lose its
update (SC-003). It is also the claim that stops double sending, as `tasks.guest_notice_*` is
today. A row per change keeps the earlier outcome when a move is undone before it is sent.

**Alternatives considered**: columns on `bookings` (one change overwrites the state of a send in
progress, and every send would look like a booking edit); reusing `proactive_messages` (its
statuses, caps, credits and opt-out rules do not apply here).

The newest row is picked by id: ids are time-ordered UUIDs, and Postgres has no `max(uuid)`, so
`latestOfMany()` is not used.

## R4. Where updates are recorded

| Change | Recorded in | Kind |
|---|---|---|
| Pending → confirmed | `BookingService::confirm()` | `confirmed` |
| Waiting → cancelled | `cancel()` | `declined` |
| Other cancel | `cancel()` | `cancelled` |
| Cancel that answers the guest's open request | `cancel()` | `cancelled_on_request` |
| Date, time or activity changed | `update()` | `moved` |
| Reservation ended | `ReservationBookings::end()` | `reservation_ended`, one batch per guest |
| Cancellation request declined | `BookingCancellationService::decline()` | `cancellation_declined` |

Nothing is recorded when the booking's `last_date` is before today in hotel time, when `create()`
runs (instant confirmation and import), or for attended, no-show, party, notes, value and links.
`moveTo()` returning false (a repeated click) records nothing.

A waiting booking the guest asked to cancel, and staff approve, is `cancelled_on_request`, not
`declined`.

## R5. Sending

**Decision**: `SendBookingUpdateJob(batchId)` on the `realtime` lane, dispatched after commit.

- It claims the batch's rows (`pending` → `sending`) in one update, then reads switches, guest and
  bookings as they are now.
- Each switched-on channel gets one result: `sent`, `failed`, `window_closed` or `no_address`. A
  switched-off channel gets `off`. Any `sent` makes the row `told`; otherwise it is `not_told`.
- A channel is marked `sending` before its call and settled right after. A worker that takes over
  a dead claim never resends a channel left at `sending`; it settles it as `failed`. This keeps
  FR-018 at the cost of a rare false "Guest not told", which staff can act on.
- A refused WhatsApp call is retried as today. A connection timeout is not, because the message
  may have gone out.
- `WithoutOverlapping` on the guest keeps two updates in order.
- `failed()` settles the rows as `not_told`. It also runs for a suspended hotel
  (`SkipIfHotelSuspended`), so nothing is left pending there.
- It logs the seconds from the change to the send, as `SendGuestRequestNoticeJob` does, so the
  1-minute goal (SC-002) can be measured.
- `FollowUpBookingsJob` runs every 5 minutes and settles as `not_told` any row still `pending` or
  `sending` 15 minutes after it was recorded or claimed: its send job was lost. A channel with no
  result becomes `failed`; one already `sent` keeps the row `told`. A send job that turns up later
  finds nothing to claim, so nothing goes out late.

**Rationale**: same shape as `SendGuestRequestNoticeJob` and `SendProactiveMessageJob`, but both
channels are attempted and there is no fallback between them (FR-014, FR-015).

**Alternatives considered**: two queued jobs, one per channel (the combined result then needs its
own coordination); extending `SendGuestRequestNoticeJob` (its unit is a task and its rule is a
fallback).

No AI runs and no credits are used, like today's request notices. `ProactiveGuardrails` is not
involved, so an opted-out guest is still told (FR-021).

A WhatsApp update is also added to the guest's conversation, so the concierge and staff see it.
`ConversationAppender` gains a parameter for the message's meta: today it always marks the message
as proactive.

## R6. Several changes before the message goes out

**Decision**: when a change is recorded, the booking's `pending` rows of kind `confirmed` or
`moved` become `superseded`, in an update that the job's claim cannot overlap. The new row then is:

| Unsent | New change | Result |
|---|---|---|
| `moved` | `moved` | one `moved`, comparing with the first unsent schedule |
| `moved` | moved back to that schedule | nothing; the booking shows its earlier update again |
| `confirmed` | `moved` | `confirmed`, with the new details |
| `confirmed` or `moved` | any cancellation | the cancellation only |
| `moved` | `confirmed` | `confirmed`, with the new details |

An unsent `cancellation_declined` is superseded only by a cancellation, because it carries staff's
note.

**Rationale**: one row, `previous_schedule`, holds what the guest last knew. If the job has already
claimed the row, the new change simply sends its own message after it.

## R7. Existing cancellation notices

**Decision**: `Task::queueGuestNotice()` stops handling cancellation requests, and their branch
leaves `SendGuestRequestNoticeJob`. Both answers go through `BookingUpdates`. The two cancellation
texts move from `guest_notices` to `booking_updates`.

**Rationale**: one path means one message per cancellation (FR-017). `BookingService::cancel()`
already closes the open request, so it knows whether the cancel answers one.

**Consequence**: `guest_notice_*` stays null on cancellation request tasks from now on. The task
screen must read the booking's `guest_update`. `CancellationOutcomeNoticeTest` changes with the
rule: when WhatsApp fails or is off, email is no longer a fallback but a channel of its own.

## R8. Settings

**Decision**: a new hotel-only section `bookings` with `confirmation_mode`,
`guest_whatsapp_updates` and `guest_email_updates`, gated by `booking_settings.view` and
`booking_settings.update`. No default for employees without a role.

**Rationale**: the catalogue, writer, audit and routes of spec 039 need no change. None of the
existing sections fits: `operations` is about teams and housekeeping, `notifications` about staff.

**Alternatives considered**: account-level inheritance. The spec asks for a setting per hotel.

## R9. Staff notices and the reminder

**Decision**: two notice kinds, both for holders of `bookings.update_status`:
`booking.approval_needed` (email on by default) and `booking.concierge_confirmed` (email off). The
reminder is a second `booking.approval_needed` with its own subject.

**Rationale**: the email default belongs to the kind, so two defaults need two kinds. One kind for
notice and reminder means one preference controls both.

The reminder time is stored in `bookings.approval_reminder_at`:

- 6 hours after the booking, or halfway to its start if that is sooner;
- a booking with a date but no time starts at 00:00 hotel time;
- with no date, or a start not after the booking was made, 6 hours;
- recalculated from the same rule when a waiting booking moves, if not yet sent.

`FollowUpBookingsJob` (R5) also sends the reminders. It takes due rows and clears the column, through
`BookingService`, before the notice is delivered, so later runs and staff hired since do not get
it again. Hotel loop and isolation follow `NotifyOverdueTasksJob`.

**Alternatives considered**: a delayed queue job per booking (a move would need to cancel it, and
the database queue cannot).

## R10. Bookings an activity change affects

**Decision**: `App\Services\ActivityBookings::noLongerFitting()` runs after the activity is saved,
in the same transaction, for `PATCH` and `DELETE /api/activity/{id}`. It checks only the rules the
edit touched:

- closed: `is_active`, deletion, season, closure periods and opening hours. A booking is listed when
  any of its days from today on is closed or, if the hours changed, its start is outside them;
- over capacity: only when `daily_capacity` was lowered or set. Each day whose load is above it,
  with all its live bookings.

`ActivityAvailabilityService` provides both rules, so the warning and the booking check agree.
Saving the activity takes the row lock that booking uses, so a booking being made at that moment is
either listed or refused.

**Rationale**: checking everything on every edit would list bookings that staff deliberately put
over capacity each time someone fixes a typo.

**Alternatives considered**: a preview route, as for reservations. The spec asks to show the
bookings, and unlike a reservation's end the change alters none of them.

**Admin AI**: it has no tool that changes an activity, only one that creates it. FR-027 needs
nothing there. A future tool must use this service.

## R11. Email address given in chat

**Decision**: a new concierge tool, `SaveGuestEmailTool`, offered only when email updates are on and
the guest has no address. `CreateBookingTool` adds a line suggesting the question to its answer, at
most once per guest in 24 hours, held in the cache. The prompt says to ask only then.

**An address typed in chat must not identify the guest.** `Guest` recomputes `identity_hash` from
the email on save, and `findForReservation()` attaches a new reservation to the guest whose hash
matches. A guest who types someone else's address would later receive that person's reservation in
their own chat. So a new flag `guests.email_from_chat` is set by the tool, and
`computeIdentityHash()` ignores the email while it is set. Staff changing the address clears it.

**Rationale**: the constitution requires conservative identity resolution. With the flag, every
reader of `guests.email` works unchanged.

**Alternatives considered**: a separate `contact_email` column (every sender and screen must then
choose between two); refusing an address another guest already has (does not help when the real
owner books later, and tells the guest that the address is known here).

**Accepted limit**: the flag clears only when staff enter a different address. Staff who find the
address correct have no way to mark it as checked, so it still does not identify the guest. They are
recognised by phone number, and a "checked" action can be added later if hotels ask for it.

**Vouchers**: `ReservationVoucherAutoSend` skips an address with the flag (owner, 2026-12-22). Staff
sending a voucher by hand see the address and may use it.

**Limit**: the once-per-24-hours rule is enforced for the suggestion. That the model does not ask
on its own is a prompt rule, checked by evaluation.

## R12. Repeated concierge requests

**Decision**: `repeatedAiBooking()` also recognises a repeated free-text booking, by guest, name,
schedule and party.

**Rationale**: today it covers catalogue bookings only. A retried chat message could then create a
second free-text booking and a second staff notice.

**Limit**: free-text bookings have no activity lock, so this covers one attempt after another, not
two at the same instant. The inbound message is already processed once at a time.

## R13. AI evaluation

The concierge's prompt and tools change, so `eval:compare` is the way to measure them. It costs
money: it runs only after the owner agrees. New cases to write: a waiting booking is not called
confirmed, and the email question is asked once and never blocks.
