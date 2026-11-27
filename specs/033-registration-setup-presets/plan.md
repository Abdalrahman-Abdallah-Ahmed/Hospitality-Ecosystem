# Implementation Plan: Registration Setup Flow with Property Presets

**Branch**: `033-registration-setup-presets` | **Date**: 2026-11-27 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/033-registration-setup-presets/spec.md`

## Summary

Registration stays as it is: `POST /api/register` creates the owner and the hotel, and the hotel already gets the default Housekeeping and Maintenance teams and categories (research R1). A new owner-only `/api/hotel-setup` API drives a short wizard. It serves the six presets and the questions from a code-defined catalog, recommends a preset from the answers, and previews room numbers. It applies a preset in one locked transaction: room types with optional prices, rooms numbered in one of five formats, teams, task categories, staff roles, activity categories, and any empty housekeeping settings. It can undo that apply while nothing depends on it, and it can dismiss the reminder. State lives in a new `hotel_setups` table, one row per hotel, which also records the ids each apply created so undo can remove exactly those. `HotelResource` exposes `setup` on register, login, `/user` and the hotel record.

## Technical Context

**Language/Version**: PHP 8.4

**Primary Dependencies**: Laravel 13, Sanctum, Pest 4

**Storage**: PostgreSQL + pgvector. One new table (`hotel_setups`); no change to existing tables.

**Testing**: Pest feature tests on the real Postgres container. Module run `tests/Feature/Core`, then `composer test`.

**Target Platform**: Linux server, JSON API

**Project Type**: Web service (backend only; the frontend wizard follows from a changes doc via `/frontend-apply-changes`)

**Performance Goals**: an apply of the 1,000-room maximum completes in one request well inside the API timeout (target under 5 s). The catalog, recommendation and preview are a few queries each. The preview loads taken room numbers once.

**Constraints**: the apply is all-or-nothing, and two at once can't both succeed (R7). Preview output must equal apply output (R11). The default teams and settings are never overwritten or removed (R1). There are no new permissions (R8).

**Scale/Scope**: 7 endpoints, 1 table, 6 enums, 1 model, 3 support or service classes, 1 controller, 3 form requests, 7 test files, and 4 docs touched.

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-checked after Phase 1 design.*

| Principle | Status | Notes |
|-----------|--------|-------|
| I. PMS is the system of record | **Pass** | Presets write ordinary structured records through the existing models. No AI is involved |
| II. Preserve and Evolve | **Pass** | Registration, `HotelOperationalDefaults`, room/room-type/team rules are reused unchanged. Presets build on the defaults instead of replacing them (R1). Room creation follows `RoomController::store` (available + clean) |
| III. Tenant Isolation | **Pass** | `HotelSetup` uses `BelongsToHotel`. Every route works on `resolveHotel()` only, with no id in the URL. Bulk writes stamp `hotel_id` from the hotel. `HotelSetupIsolationTest` proves hotel B is untouched, and each route is listed in the entry-point inventory (R14) |
| IV. Permission-Based Authorization | **Pass, justified** | No `Permission` case: the action creates staff roles with permissions, so CLAUDE.md requires it to stay outside the enum. The gate is a `HotelPolicy::setup` ability (owner of this hotel's account), like the owner-only rules in `UserPolicy`. No super admin bypass: `no_super_admin` refuses their token. Impersonation is unchanged (R8) |
| V. AI through tools | **N/A** | No agent or tool changes |
| VI. Auditability | **Pass** | One `hotel_setup.applied`, `.undone` or `.reminder_dismissed` event each, with counts. Per-row events are paused for the bulk write, following the import precedent (R9). During impersonation the actor is the super admin |
| VII. Data Integrity and Idempotency | **Pass** | One transaction under a hotel row lock. A unique `hotel_setups.hotel_id`. A repeat apply gets 409. Undo is blocked by any dependent record and force-deletes only ids it created (R5, R7) |
| VIII. Tested at the Domain Boundary | **Pass** | Seven feature test files cover the rules, authorization, isolation, concurrency and undo (quickstart) |
| IX. Spec-Driven | **Pass** | Spec with two clarify rounds precedes this plan. One planning finding (default teams) was written back into the spec |
| Room Inventory rules | **Pass** | Room type and room stay separate. Rooms require a number and a type, and floor and building are filled by the matching formats. Status and housekeeping status are set separately |
| Tasks/Housekeeping rule "every hotel has a default Housekeeping team" | **Pass** | Undo never removes defaults (they are *existing*, not *created*) |
| i18n (English and Arabic) | **Pass, scoped** | Preset item names are English by clarified decision. They are ordinary data the owner can rename. The client translates wizard labels from the enum keys |

**Post-design re-check**: unchanged. The design adds one hotel-scoped table, no permission, and endpoints that all go through the tenant stack.

## Project Structure

### Documentation (this feature)

```text
specs/033-registration-setup-presets/
├── spec.md
├── plan.md                    # this file
├── research.md                # R1–R15
├── data-model.md              # hotel_setups, enums, catalog data, validation
├── quickstart.md              # test map and manual API walk-through
├── contracts/
│   └── hotel-setup-api.md     # 7 endpoints + HotelResource.setup
├── checklists/
│   └── requirements.md
└── tasks.md                   # /speckit-tasks (not created here)
```

### Source Code (repository root)

```text
app/
├── Enums/
│   ├── PropertyType.php  PropertySize.php  PropertyFacility.php
│   ├── PropertyPreset.php  RoomNumberingFormat.php  HotelSetupStatus.php
├── Models/
│   ├── HotelSetup.php                      # new, BelongsToHotel
│   └── Hotel.php                           # + setup(): HasOne
├── Support/Setup/
│   ├── PresetCatalog.php                   # the six presets, keys, capacities, roles' permissions
│   ├── PresetRecommender.php               # detection rules → preset + rule + reason
│   └── RoomNumberPlanner.php               # pure numbering + limits (preview == apply)
├── Services/
│   └── HotelSetupService.php               # catalogFor(hotel), apply, undo, blockers, dismiss
├── Http/
│   ├── Controllers/Core/HotelSetupController.php
│   ├── Requests/Setup/
│   │   ├── SetupAnswersRequest.php          # recommendation
│   │   ├── RoomPreviewRequest.php
│   │   └── ApplySetupRequest.php
│   └── Resources/
│       ├── HotelSetupResource.php
│       └── HotelResource.php                # + setup (whenLoaded)
├── Policies/HotelPolicy.php                 # + setup()
database/migrations/2026_11_27_000001_create_hotel_setups_table.php
routes/api.php                               # 7 routes in the tenant group
app/Http/Controllers/Auth/*                  # load hotel.setup on register / login; /user route too
tests/
├── Feature/Core/
│   ├── HotelSetupCatalogTest.php  HotelSetupRecommendationTest.php  RoomNumberPlannerTest.php
│   ├── HotelSetupApplyTest.php  HotelSetupUndoTest.php
│   ├── HotelSetupAuthorizationTest.php  HotelSetupIsolationTest.php
└── Inventory/entry_points.php               # + 7 routes covered_by isolation tests
docs/
├── hotel-setup-api-documentation.md         # new
├── hotel-api-documentation.md               # + setup key
└── auth / register docs                     # + hotel.setup in responses
```

**Structure Decision**: a Core module (hotels and accounts), following the existing layered layout: thin controller → form requests → `HotelSetupService` → models, with framework-free helpers in `app/Support/Setup`. The catalog, recommender and planner have no database access except the taken-numbers and existing-name lookups, which the service passes in, so they can be tested exhaustively.

## Design notes

- **Apply order inside the transaction** (`HotelSetupService::apply`):
  1. Lock the hotel row and read the setup row. If it is `completed`, return 409.
  2. Resolve the kept items and which of them already exist.
  3. Refuse with 422 if there is nothing to create.
  4. Inside `EventLogger::withoutRecording`: teams (restore trashed), task categories, room types (with price), staff roles, activity categories, rooms (planner output).
  5. Fill the empty settings.
  6. Write the setup row, with the created and restored ids.
  7. Record `hotel_setup.applied`.
- **Undo order**:
  1. Lock the hotel row.
  2. Compute the blockers (R5). Return 409 with them if any.
  3. Inside `withoutRecording`: force-delete rooms, room types, task categories, staff roles, activity categories and teams; soft-delete restored teams.
  4. Null the filled settings.
  5. Reset the row.
  6. Record `hotel_setup.undone`.
- **Exclude cascade**: excluding `team.x` drops every `task_category.x.*`. Excluding an item that already exists is ignored. The cascade is resolved once in the service and reused by the preview.
- **Rooms under an existing type**: allowed. The rooms are created and recorded; the type is not, and its price is untouched (R6).
- **Response for skipped numbers**: the apply returns the numbers actually used. The preview reports `skipped_numbers`, so a stale preview is visible (spec edge case).

## Complexity Tracking

No constitution violations to justify. Keeping this out of the `Permission` enum is required by CLAUDE.md, not an exception.
