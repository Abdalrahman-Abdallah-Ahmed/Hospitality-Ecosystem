# Implementation Plan: Super Admin Event Log

**Branch**: `054-superadmin-event-log` | **Date**: 2026-12-28 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/054-superadmin-event-log/spec.md`

## Summary

Platform events are already rows of `event_log`, written by `EventLogger::recordPlatform()`. Each new row gets a
platform mark, its account and a readable subject name. Super admins read them at
`GET /api/superadmin/event-log`, with `/filters`, reusing the hotel log's query and entry shape. Super admin
sign-ins start being recorded the same way. Decisions are in [research.md](research.md).

## Technical Context

**Language/Version**: PHP 8.4, Laravel 13

**Primary Dependencies**: Sanctum, Pest 4. Nothing new to install.

**Storage**: PostgreSQL. One migration: two columns and two partial indexes on `event_log` ([data-model.md](data-model.md)).

**Testing**: Pest on real Postgres ([quickstart.md](quickstart.md)).

**Target Platform**: Linux server, 2 GB. No new job, lane or worker.

**Project Type**: JSON API web service. The separate frontend follows from a handoff.

**Performance Goals**: one page within 2 seconds with 1 million rows in `event_log`, with any single filter.

**Constraints**: rows are append-only. No password, code or token in a row. Recording a sign-in never slows it, fails it or reveals that an account exists. The hotel log's behaviour does not change.

**Scale/Scope**: 1 migration, 2 read endpoints, 3 newly recorded sign-in events, 8 models given a log name.

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

| Principle | Result | Evidence |
| --- | --- | --- |
| I. PMS system of record | Pass | Read-only view of recorded events |
| II. Preserve and Evolve | Pass | Same table, writer, query and entry resource; nothing replaced |
| III. Tenant Isolation | Pass | The list requires the platform mark, so a hotel's row cannot appear ([R1](research.md#r1-what-marks-a-platform-event)). Platform rows still have no hotel, so no hotel's log holds them |
| IV. Permission-Based Authorization | Pass | Routes sit in `routes/superadmin.php`, behind `super_admin`. No policy changes and no bypass on hotel data ([R5](research.md#r5-access)) |
| V. AI through tools | Not affected | No agent or tool changes |
| VI. Auditability | Pass | Makes administrative records readable and closes the super admin sign-in gap |
| VII. Integrity and idempotency | Pass | Rows are still written in the change's own transaction. Sign-ins are written after the response, as for staff |
| VIII. Tested at the boundary | Pass | API, isolation, access, recorder and sign-in tests |
| IX. Spec-driven delivery | Pass | Spec 054 |
| API Design | Pass | `apiResponse()` with a Resource. The filter choices are a plain array, as in the hotel log. No breaking change |
| Internationalization | Pass | English and Arabic names; most exist already |

**Gate result**: Pass. Re-checked after Phase 1: unchanged.

## Project Structure

### Documentation (this feature)

```text
specs/054-superadmin-event-log/
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/superadmin-event-log-api.md
├── frontend-changes.md   # written during implementation, read by the handoff skill
└── tasks.md              # /speckit-tasks
```

### Source Code (repository root)

```text
database/migrations/2026_12_28_000001_mark_platform_events.php    # new
app/Models/EventLog.php                            # columns, account()
app/Models/{HotelGroup,Plan,PlanVersion,Subscription,Order,CreditRateSet,TopupPack,ExchangeRate}.php   # eventLogName()
app/Support/Audit/
├── EventLogger.php            # mark, account, super admin sign-ins
├── EventLogQuery.php          # new: the filters both logs share
├── EventLogFilters.php        # choices for the platform log
└── HistorySubjects.php        # platform record types, kept out of the hotel's choices
app/Http/Controllers/Core/EventLogController.php               # uses EventLogQuery
app/Http/Controllers/Superadmin/EventLogController.php         # new
app/Http/Controllers/Auth/AuthenticatedSessionController.php   # stops skipping super admins
app/Http/Requests/Superadmin/EventLogIndexRequest.php          # new
app/Http/Resources/Superadmin/EventLogEntryResource.php        # new, extends the hotel log's
app/Console/Commands/SeedBenchmarkVolumeCommand.php            # platform rows, for SC-004
routes/superadmin.php
lang/{en,ar}/labels.php, lang/ar.json

tests/Feature/Superadmin/{EventLogTest (new),AccessGuardTest,PlatformAuditTest}.php
tests/Feature/Core/{SignInsRecordedTest,RecordedTypesTest,EventLogFiltersTest}.php
tests/Feature/Invariants/TranslationCompletenessTest.php

docs/superadmin-event-log-api-documentation.md     # new
docs/{event-log-api-documentation,event-log-performance}.md
CLAUDE.md                                          # Activity log section
```

**Structure Decision**: The existing Laravel layout. New classes go in the `Superadmin/` folders beside their
siblings, and shared code stays in `app/Support/Audit/`.

## Frontend

A new platform log screen in the super admin area. This repository never edits the frontend: after the backend is
finished, `frontend-apply-changes` hands over `frontend-changes.md`.

## Complexity Tracking

No violations.
