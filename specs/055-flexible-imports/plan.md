# Implementation Plan: Flexible Imports for Rooms, Activities and Sales

**Branch**: `055-flexible-imports` | **Date**: 2026-12-30 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/055-flexible-imports/spec.md`

## Summary

One import flow for rooms, activities and sales: upload any spreadsheet, match its columns and
names, check, import. A file is saved whole or not at all. It shares the column matching code with the
reservation import, whose own flow does not change. Checks answer in the request; imports run in a job
on the existing `imports` lane. Decisions are in [research.md](research.md).

## Technical Context

**Language/Version**: PHP 8.4, Laravel 13

**Primary Dependencies**: Nothing new. `maatwebsite/excel` reads the files, as today.

**Storage**: PostgreSQL, two new tables in one migration ([data-model.md](data-model.md)). Files go on the
private disk the reservation import uses.

**Testing**: Pest on real Postgres ([quickstart.md](quickstart.md)).

**Target Platform**: Linux server, 2 GB. One new import job on the existing `imports` lane, one hourly
prune job on `default`. No new worker.

**Project Type**: JSON API. Screens follow through [frontend-changes.md](frontend-changes.md).

**Performance Goals**: 5,000 rows ready to match in 10 s, checked or imported in under a minute (SC-006).
Hotel data is loaded once per file, never per row.

**Constraints**: All or nothing; safe to retry; reservation imports unchanged; job timeout 300 s.

**Scale/Scope**: 2 tables, 6 endpoints added, 1 removed, 2 jobs, 3 kinds, no new permission.

## Constitution Check

Checked against v3.1.1.

| Principle | Result | Evidence |
| --- | --- | --- |
| I. PMS system of record | Pass | Writes the existing records; the upload is temporary |
| II. Preserve and Evolve | Pass | Shares the mapping code, `SaleService`, `PlanLimits`, parsers. The new flow is justified in R1; the replaced sales upload in R9 |
| III. Tenant Isolation | Pass | `BelongsToHotel` on both tables; the job runs in `runForHotel()`; list values must be the hotel's |
| IV. Permission-Based Authorization | Pass | `ImportUploadPolicy` through `allows()`, by kind |
| V. AI through tools | n/a | No AI |
| VI. Auditability | Pass | One event per import, each record's own history, the user as actor |
| VII. Integrity and idempotency | Pass | One transaction including the status; advisory lock; safe retry (R4) |
| VIII. Tested at the boundary | Pass | API tests per kind, isolation, permissions, concurrency |
| IX. Spec-driven | Pass | Spec 055 |
| Room Inventory | Pass | Room and housekeeping status are not importable |
| Import and Migration | Pass | Normalizes, validates, reports errors, repeatable; reservations preserved |
| API Design | Pass with a break | `POST /api/sales/import` removed; in the contract and `latest-changes`; no production clients |

Re-checked after Phase 1: unchanged.

## Project Structure

```text
specs/055-flexible-imports/   plan.md, research.md, data-model.md, quickstart.md, contracts/, frontend-changes.md

app/
├── Enums/ImportKind.php, ImportUploadStatus.php                  (new)
├── Models/ImportUpload.php, ImportMatch.php                      (new)
├── Models/Room.php                                               recountingOnce()
├── Policies/ImportUploadPolicy.php                               (new)
├── Http/Controllers/ImportExport/ImportUploadController.php      (new)
├── Http/Controllers/Finance/SaleController.php                   import() removed
├── Http/Requests/                                                StoreImportUploadRequest, ShowImportUploadRequest, RunImportRequest (new); ImportSalesRequest removed
├── Http/Resources/ImportUploadResource.php                       (new)
├── Jobs/RunImportJob.php, PruneImportUploadsJob.php              (new)
├── Services/Imports/ImportRunner.php                             (new) check, and import in one transaction
└── Support/Import/
    ├── SheetReader.php, ColumnScreen.php, ColumnMapCheck.php     (new) shared; the reservation classes delegate to them
    ├── DateTimeParser.php                                        (new)
    ├── AmountParser.php                                          decimal mark, price()
    └── ImportScreenBuilder.php, Kinds/KindImport.php (base class), RoomImport.php, ActivityImport.php, SaleImport.php, NameMatcher.php
app/Support/Sales/SaleImportFile.php                              moves into Kinds/SaleImport.php
config/imports.php                                                (new) known headings per kind, limits
database/migrations/2026_12_30_000001_create_import_uploads_and_matches.php
lang/{en,ar}/labels.php, lang/ar.json                             fields, two events, messages
routes/api.php, routes/console.php
tests/Feature/ImportExport/                                       one file per kind, plus upload, matching, job
tests/Inventory/entry_points.php and the invariant datasets       new routes and jobs
docs/imports-api-documentation.md (new), sales, room, activity, staff-roles, history docs, latest-changes-2026-12-30.md
```

**Structure Decision**: The existing Laravel layout. A kind implements three things: its fields, checking
rows, and writing the checked rows. Everything else is shared.

## Delivery Order

1. Pull the shared matching code out of the reservation classes; its tests must pass unchanged.
2. Tables, upload, show, list, discard, prune, remembered matches (US5 base).
3. Runner, job and rooms, with name matching (US1).
4. Activities (US2), then updates for both (US3).
5. Sales on the new flow, old endpoint removed (US4).
6. Invariants, docs, a note in spec 049 that FR-013 and part of FR-029 are superseded, `/simplify`, full
   run, frontend handoff.

Pushing to main deploys, and step 5 breaks today's sales upload screen until the frontend ships. Push the
two together.

## Complexity Tracking

No violations.
