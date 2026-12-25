# Implementation Plan: Unified Activity Log

**Branch**: `050-unified-activity-log` | **Date**: 2026-12-25 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/050-unified-activity-log/spec.md`

## Summary

`event_log` becomes the only activity table. It takes over what `ai_activities` holds, and AI details are
stamped on the audit row itself, so one AI change is one entry. Six models that were not recorded now are,
along with sign-ins. Admins read everything at `GET /api/event-log`, with filters. Record history keeps its
endpoint. `GET /api/ai-activity` and its table are removed. Decisions are in [research.md](research.md).

## Technical Context

**Language/Version**: PHP 8.4, Laravel 13

**Primary Dependencies**: Sanctum, `laravel/ai`, Pest 4. Nothing new to install.

**Storage**: PostgreSQL. Two migrations: columns and indexes on `event_log`; then rows carried over and `ai_activities` dropped ([data-model.md](data-model.md)).

**Testing**: Pest on real Postgres ([quickstart.md](quickstart.md)).

**Target Platform**: Linux server, 2 GB. No new job, lane or worker.

**Project Type**: JSON API web service; the separate frontend follows from a handoff document.

**Performance Goals**: one page within 2 seconds at 1 million entries in a hotel, with any single filter.

**Constraints**: rows are append-only. No password, token, message text or cost is shown. Recording a sign-in never slows it, fails it or reveals that an account exists.

**Scale/Scope**: 2 migrations, 2 new endpoints, 1 removed, 6 newly recorded models, 3 new sign-in events, 4 classes and 1 trait removed.

**Depends on**: spec 049 (simple sales), committed to `main` (399b084). It replaces
transactions with sales and edits files this feature also edits (`HistorySubjects`, `Hotel`,
`routes/api.php`, the invariant tests). Start implementation from a branch that contains 049. Then:

- The history panel's `transaction` becomes `sale`.
- 049 adds the `Sale` model and is the first to use the `import` actor kind. Recheck this plan against 049 once it is committed.
- Old entries name the removed `Transaction` class. The log never loads the record behind an entry, so they stay readable, with a null record type.

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

Checked against v3.1.0.

| Principle | Result | Evidence |
| --- | --- | --- |
| I. PMS system of record | Pass | The log records changes. Spec 049's `RoomOccupancy` reads `stay.room_moved` rows from it; this feature keeps those rows and their shape |
| II. Preserve and Evolve | Pass | Extends `event_log` and `EventLogger`. Everything the AI list showed stays available except `changes_count` ([R2](research.md#r2-one-entry-per-ai-change)). The removed endpoint has a documented mapping |
| III. Tenant Isolation | Pass | The ordinary `BelongsToHotel` scope is the only rule, never lifted. Account-wide settings get one row per hotel ([R7](research.md#r7-account-wide-settings)) |
| IV. Permission-Based Authorization | Pass, with note | Admin-only through a policy, like users and staff roles, because the log shows security events ([R8](research.md#r8-access)). No super admin bypass |
| V. AI through tools | Pass | Tools and their authorization are unchanged |
| VI. Auditability | Pass | Closes gaps in administrative changes. AI entries name the AI. Conversation text stays separate |
| VII. Integrity and idempotency | Pass | Audit rows stay in the change's transaction. A failed AI attempt is recorded after the rollback, as today |
| VIII. Tested at the boundary | Pass | API, recorder, migration, isolation and access tests |
| IX. Spec-driven delivery | Pass | Spec 050, clarified 2026-12-25 |
| Provider cost hidden from hotels | Pass | Usage only; `CostVisibilityTest` covers the new endpoints |
| Security and privacy | Pass | Name-only fields, and text hidden in the list ([R10](research.md#r10-text-that-must-not-be-shown)) |
| Rule 16, conversations and AI audit separate | Pass | Entries hold a conversation id only |
| API Design: breaking changes documented | Pass | Removal of `/api/ai-activity`, in the latest-changes document |

**Gate result**: Pass. Re-checked after Phase 1: unchanged.

## Frontend

The AI activity screen is removed and its content moves to the activity log: [contracts/activity-log-screen.md](contracts/activity-log-screen.md).

## Project Structure

### Documentation (this feature)

```text
specs/050-unified-activity-log/
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/{event-log-api,activity-log-screen}.md
└── tasks.md            # /speckit-tasks
```

### Source Code (repository root)

```text
database/migrations/2026_12_26_000001_extend_event_log.php                  # new
database/migrations/2026_12_26_000002_move_ai_activities_to_event_log.php   # new
app/Enums/EventResult.php                          # renamed from AiActivityResult
app/Models/EventLog.php
app/Models/AiActivity.php                          # removed
app/Models/{User,Team,TaskCategory,ActivityCategory,HotelPolicy,Hotel}.php   # now recorded
app/Models/RecommendationOutcome.php               # one entry per guest answer
app/Models/Concerns/RecordsEvents.php              # name-only fields, skip hook, record name
app/Models/Concerns/RecordsImpersonatedWrites.php  # removed
app/Support/Audit/
├── EventLogger.php                # AI columns, names, result
├── HistorySubjects.php            # slugs for every recorded type
├── EventLogFilters.php            # new: choices for the filters endpoint and validation
└── HiddenText.php                 # new: text the list leaves out
app/Support/Ai/{AiActivityRecorder,AiActionRecorder,AiRun}.php
app/Observers/RecommendationOutcomeObserver.php
app/Http/Controllers/Core/EventLogController.php   # new
app/Http/Controllers/Core/UserController.php       # loses its own role event
app/Http/Controllers/Auth/{AuthenticatedSession,Password,RegisterUser}Controller.php
app/Http/Controllers/AiPlatform/AiActivityController.php   # removed
app/Http/Requests/{EventLogIndexRequest (new),AiActivityIndexRequest (removed)}.php
app/Http/Resources/{EventLogEntryResource (new),AiActivityResource (removed)}.php
app/Policies/EventLogPolicy.php                    # browse()
app/Services/Settings/SettingsWriter.php           # one entry; account changes per hotel
app/Console/Commands/SeedBenchmarkVolumeCommand.php   # --events
routes/api.php

tests/Feature/{Core,AiPlatform,Recommendations,Concierge,Billing,Superadmin,Invariants}/
tests/Pest.php, tests/Inventory/entry_points.php

docs/event-log-api-documentation.md                # new
docs/ai-activity-api-documentation.md              # removed
docs/{history,user-management,hotel,staff-roles,settings,superadmin-impersonation}-api-documentation.md
docs/latest-changes-<date>.md
CLAUDE.md                                          # recording rules; drop RecordsImpersonatedWrites
```

**Structure Decision**: The existing Laravel layout. The endpoint is named `event-log`, not
`activity-log`, because *activities* are something hotels sell in this API.

## Delivery order

Each step leaves the application working:

1. First migration, `EventResult`, and the new columns filled by `EventLogger`. Nothing reads them yet.
2. `GET /api/event-log` and its filters, admin-only, with isolation and access tests (Stories 1 and 2).
3. AI runs, refusals and outreach written to `event_log`; duplicates merged; old rows carried over; `ai_activities` and its endpoint removed (Story 3).
4. The six models, with `RecordsImpersonatedWrites` removed in the same step (Story 4).
5. Sign-ins and account-wide settings (Story 4).
6. History panel checked against the unified log (Story 5).
7. Performance measurement, and any index it calls for.
8. Documentation, `/simplify`, Pint and `composer test`.
9. Frontend handoff ([frontend-changes.md](frontend-changes.md)). This repository never edits the frontend. Both are released together.

## Complexity Tracking

No violations.
