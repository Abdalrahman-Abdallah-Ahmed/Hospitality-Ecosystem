# Implementation Plan: Booking Lifecycle

**Branch**: `048-booking-lifecycle` | **Date**: 2026-12-22 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/048-booking-lifecycle/spec.md`

## Summary

`BookingService` stays the only writer of bookings. It now decides whether a concierge booking is
confirmed or waits, and records what the guest must be told in the same transaction as the change.
A new job sends that by WhatsApp and email, as a new hotel settings section allows, and stores the
result on the record. Staff hear about new bookings through two new notice kinds and one reminder.
Activity edits return the bookings that no longer fit. Decisions are in [research.md](research.md).

## Technical Context

**Language/Version**: PHP 8.4, Laravel 13

**Primary Dependencies**: `laravel/ai`, Sanctum, database queue, Pest 4. Nothing new to install.

**Storage**: PostgreSQL. One additive migration: a new table and three columns ([data-model.md](data-model.md)).

**Testing**: Pest on real Postgres, including two-connection tests ([quickstart.md](quickstart.md)).

**Target Platform**: Linux server, 2 GB. No new route, lane or worker. Two new jobs: one `realtime`, one `default` every 5 minutes.

**Project Type**: JSON API web service; the separate frontend follows from a handoff document.

**Performance Goals**: 95% of updates sent within 1 minute. The booking list adds one query for all updates, none per row.

**Constraints**: At most one message per change and channel. A failed send never undoes a change. Lock order of spec 046 kept, with booking updates last. No shipped migration edited.

**Scale/Scope**: 1 migration, 1 new model, 4 new enums, 2 new services, 2 new jobs, 1 new AI tool, 1 settings section, 2 permissions, 2 notice kinds.

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

Checked against v3.1.0.

| Principle | Result | Evidence |
| --- | --- | --- |
| I. PMS system of record | Pass | Messages are built from booking records when sent |
| II. Preserve and Evolve | Pass | Uses the existing settings, notices, window and conversation code. Why existing send jobs are not reused: [R5](research.md#r5-sending) |
| III. Tenant Isolation | Pass | New table uses `BelongsToHotel`; both jobs run in `runForHotel()`; isolation tests for settings, updates and notices |
| IV. Permission-Based Authorization | Pass | Two new permissions, tested with and without. Affected bookings hide details without `bookings.view` |
| V. AI through tools | Pass | The hotel's setting confirms a booking, in the service; the model cannot choose. The concierge still cannot cancel |
| VI. Auditability | Pass | Automatic confirmations, message results, saved addresses and settings are audited |
| VII. Integrity and idempotency | Pass | Update saved with the change; claims, per-channel results and receipts stop duplicates |
| VIII. Tested at the boundary | Pass | Service, job, tool and API tests; no reliance on model output |
| IX. Spec-driven delivery | Pass | Spec 048, clarified 2026-12-22 |
| Guest Identity and WhatsApp | Pass | Booking updates by both channels are allowed since v3.1.0. WhatsApp only inside its window. An address typed in chat never identifies a guest ([R11](research.md#r11-email-address-given-in-chat)) |
| Rule 18, cancellations go to staff | Pass | Unchanged |
| Internationalization | Pass | Every new text in English and Arabic |
| API Design: breaking changes documented | Pass | `guest_notice_*` on cancellation tasks and the activity delete body, in the latest-changes document |

**Gate result**: Pass. Re-checked after Phase 1: unchanged.

## Project Structure

### Documentation (this feature)

```text
specs/048-booking-lifecycle/
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/{tenant-api,ai-tools,guest-messages}.md
└── tasks.md            # /speckit-tasks
```

### Source Code (repository root)

```text
database/migrations/2026_12_23_000001_add_booking_lifecycle.php          # new
app/Enums/{BookingConfirmationMode,BookingUpdateKind,BookingUpdateStatus,BookingUpdateOutcome}.php  # new
app/Enums/{NotificationKind,Permission}.php
app/Models/BookingUpdate.php                       # new
app/Models/{Booking,Guest,Task}.php
app/Services/
├── BookingService.php                 # mode, waiting, reminder time, records updates
├── BookingCancellationService.php     # declined request, note on approval
├── ReservationBookings.php            # one batch per guest
├── ActivityAvailabilityService.php    # exposes the closed and load rules
├── ActivityBookings.php               # new: bookings an activity change affects
├── Bookings/BookingUpdates.php        # new: record, supersede, dispatch
├── CreationNotificationService.php    # staff notices
└── GuestIdentityService.php           # ignores an address from chat
app/Jobs/{SendBookingUpdateJob,FollowUpBookingsJob}.php                  # new
app/Jobs/ProcessInboundWhatsAppMessageJob.php      # reports a lost reply
app/Jobs/SendGuestRequestNoticeJob.php             # loses its cancellation branch
app/Notifications/{ConciergeBookingNotification,BookingUpdateNotification}.php  # new
app/Support/Settings/{SettingsSection,SettingsCatalog}.php
app/Support/Activities/ActivityImpact.php          # new: result of ActivityBookings
app/Support/Ai/ConversationAppender.php
app/Ai/Tools/SaveGuestEmailTool.php                # new
app/Ai/Tools/{CreateBookingTool,GetOwnBookingsTool,UpdateBookingStatusTool,DecideBookingCancellationTool}.php
app/Ai/Agents/GuestConciergeAgent.php
app/Ai/Prompts/Concierge/Sections/RequestsBookingsEscalation.php
app/Http/Controllers/Activities/                   # booking, cancellation request, activity
app/Http/Requests/                                 # status, approval, booking list
app/Http/Resources/                                # booking, guest, activity impact
routes/console.php                                 # follow-up job
lang/{en,ar}/                                      # booking_updates (new), guest_notices, notifications, settings

tests/Feature/{Activities,Reservations,Concierge,Core,AiPlatform,ImportExport,Invariants}/
tests/Inventory/{entry_points,ai_tools}.php
evals/cases/concierge/                             # new cases, run only with approval

docs/{activity,settings,notifications,guest,staff-roles,reservations}-api-documentation.md
docs/booking-entity-documentation.md, docs/latest-changes-<date>.md
CLAUDE.md                                          # rules for booking updates
```

**Structure Decision**: The existing Laravel layout. `BookingUpdates` is a service of its own because
three services record updates and `BookingService` is already the largest class in the module.

## Delivery order

Each step leaves the application working:

1. Migration, enums, model, settings section and permissions. Behaviour does not change yet.
2. Guest updates: recording, the send job, and the existing cancellation notices moved onto it (Story 2).
3. Combined message for a reservation that ends (Story 2).
4. Confirmation mode, waiting bookings, the concierge's answers and the lost reply (Story 1).
5. Staff notices and the reminder (Story 3).
6. Bookings affected by an activity change (Story 4).
7. Email address in chat, with the identity rule in the same step (Story 5).
8. Documentation, `/simplify`, Pint and `composer test`. AI evaluation only with the owner's approval.
9. Frontend handoff, including the "Book" button (Story 6).

Updates come before the confirmation mode, so guests can already be told when staff approval is
switched on. Steps 4 and 5 ship together: turning on approval without the staff notice would leave
bookings waiting unseen.

## Complexity Tracking

No violations.
