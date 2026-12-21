# Implementation Plan: Activity Booking Bug Fixes

**Branch**: `046-booking-bug-fixes` | **Date**: 2026-12-21 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/046-booking-bug-fixes/spec.md`

## Summary

Ten booking bugs are fixed inside the existing booking domain. `BookingService` stays the only
writer of bookings: it now locks before every status change, checks the guest and the reservation,
and calculates the booking's value. One new service, `ReservationBookings`, previews and cancels
the bookings of a reservation that ends, inside the transactions that already end it. Reminder keys
include the schedule, so a moved booking gets its own reminder. See [research.md](research.md).

## Technical Context

**Language/Version**: PHP 8.4, Laravel 13

**Primary Dependencies**: `laravel/ai`, Sanctum, database queue, Pest 4. Nothing new to install.

**Storage**: PostgreSQL. One additive migration on `activities` and `bookings` ([data-model.md](data-model.md)).

**Testing**: Pest on real Postgres, with two-connection tests for the locks, in the pattern of `BookingCapacityConcurrencyTest` ([quickstart.md](quickstart.md)).

**Target Platform**: Linux server. One new read route; no new job, lane, permission or AI tool.

**Project Type**: JSON API web service

**Performance Goals**: Ending a reservation adds one selection query plus the writes for each booking cancelled. The preview adds no query per booking.

**Constraints**: One lock order everywhere: reservation → activity → booking → cancellation request. No shipped migration edited. Imports keep recording history as it was.

**Scale/Scope**: 1 migration, 2 new enums, 1 new service, 1 new controller, about 35 changed files in `app/`, 7 test folders, 6 docs.

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

| Principle | Result | Evidence |
| --- | --- | --- |
| I. PMS system of record | Pass | Values, dates and party size come from records and are checked in code |
| II. Preserve and Evolve | Pass | Extends the existing services. The one new service holds a rule four places share ([R4](research.md#r4-bookings-of-a-reservation-that-ends-b2)) |
| III. Tenant Isolation | Pass | Every query names the hotel. The new route is covered by `CrossTenantRouteTest` and its own test |
| IV. Permission-Based Authorization | Pass | The preview uses the ability of the action it previews. No permission added |
| V. AI through tools | Pass | Every AI rule is enforced in the tool or service. The Concierge still cannot cancel a booking |
| VI. Auditability | Pass | Automatic cancellations go through the model, with actor, reason and cause |
| VII. Data integrity | Pass | Cancellations share the reservation's transaction; check constraints on the new columns; reminders stay unique per schedule |
| VIII. Tested at the boundary | Pass | A failing test first for each bug |
| IX. Spec-driven delivery | Pass | Spec 046, clarified 2026-12-21 |
| MVP Boundary | Pass | No refund, payment or ledger work. Prepaid bookings are left to staff |
| Internationalization | Pass | Admin AI confirmations in English and Arabic |
| API Design: breaking changes documented | Pass | Listed in the latest-changes document, then the frontend handoff |

**Gate result**: Pass. Re-checked after Phase 1: unchanged.

## Project Structure

### Documentation (this feature)

```text
specs/046-booking-bug-fixes/
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/{tenant-api,ai-tools}.md
└── tasks.md            # /speckit-tasks
```

### Source Code (repository root)

```text
database/migrations/2026_12_22_000001_add_price_basis_and_booking_value_fields.php  # new
app/Enums/{PriceBasis,BookingEndCause}.php                    # new
app/Enums/{ActivityUnavailableReason,ProactiveSkipReason}.php
app/Models/{Activity,Booking,Reservation}.php
app/Services/
├── BookingService.php                # locks, dates, guest check, value
├── BookingCancellationService.php    # booking locked before the request
├── ActivityAvailabilityService.php   # past_time
├── ReservationBookings.php           # new: preview, end, needing attention
├── NoShowService.php, StayLifecycleService.php
├── RecommendationOutcomeService.php  # value follows the booking
└── Proactive/{ProactiveTriggerFinder,ProactiveGuardrails}.php
app/Support/Reservations/ReservationCreator.php               # cancel, delete, date change
app/Support/Import/Reservations/ReservationImportWriter.php   # stops passing the value
app/Support/Activities/DayAvailability.php
app/Support/Export/ActivitiesExport.php
app/Exceptions/ActivityUnavailableException.php
app/Http/Controllers/Reservations/ReservationBookingImpactController.php   # new
app/Http/Controllers/Reservations/{ReservationController,StayController}.php
app/Http/Controllers/Concerns/HandlesFrontDeskActions.php
app/Http/Controllers/Activities/BookingController.php
app/Http/Requests/                    # booking, activity and impact rules
app/Http/Resources/                   # activity, booking, reservation, affected booking
app/Ai/Tools/                         # see contracts/ai-tools.md
app/Ai/Prompts/Concierge/Sections/RequestsBookingsEscalation.php
routes/api.php

tests/Feature/{Activities,Reservations,Concierge,Recommendations,AiPlatform,ImportExport,Invariants}/

docs/{activity,reservations,stays,staff-roles}-api-documentation.md
docs/proactive-messages-api-documentation.md
docs/booking-entity-documentation.md, docs/latest-changes-<date>.md
```

**Structure Decision**: The existing Laravel layout. The preview is a controller of its own because
it is one read with an authorization rule that depends on the action.

## Delivery order

Each step leaves the application working:

1. Migration, enums and models.
2. Locks, lock order and attendance dates (B3, B9). Later steps cancel through this path.
3. AI identification, party size and passed times (B1, B4, B10).
4. Guest and reservation checks (B8). This comes before step 5, so a wrong link cannot get another guest's booking cancelled.
5. Bookings of an ended reservation, the preview and the Admin AI texts (B2).
6. Booking value (B5, B6).
7. Reminders (B7).
8. Documentation, `/simplify`, Pint and `composer test`. AI evaluation only with the owner's approval.

## Complexity Tracking

No violations.
