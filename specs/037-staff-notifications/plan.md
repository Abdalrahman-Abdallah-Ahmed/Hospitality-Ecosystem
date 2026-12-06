# Implementation Plan: Staff Notifications

**Branch**: `037-staff-notifications` | **Date**: 2026-12-06 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/037-staff-notifications/spec.md`

## Summary

Every staff notice is delivered to the users who **hold the permission to act on it** in the
event's hotel, checked again at delivery. Notices reach the in-app inbox (spec 035) as well
as email, and each user chooses whether non-mandatory notices also email them.

The core is three pieces:

- `NotificationKind`, an enum that is the catalogue.
- `NotificationRecipients`, which resolves recipients from permissions, with a fallback to
  admins and then the owner.
- `RoutedByKind`, a notification trait that applies channels, email preferences and the
  delivery-time recheck.

On top of these, the seven existing notices are rewired, the eight event-driven notices and
the two daily summaries are added, the inbox gains hotel and kind filters, a preferences
endpoint is added, and old notifications are pruned after 90 days. Two spec corrections
came out of the code (research R4): N5 becomes a platform alert, because every hotel shares
one WhatsApp number, and billing notices keep going to the owner and the account's admins.

## Technical Context

**Language/Version**: PHP 8.4, Laravel 13

**Primary Dependencies**: Laravel Notifications (`mail`, `database` channels), Sanctum, Pest 4

**Storage**: PostgreSQL. Existing `notifications` (jsonb `data`); new
`notification_receipts` and `notification_preferences`

**Testing**: Pest feature tests against real Postgres, in module folders (quickstart.md)

**Target Platform**: Linux server, database queue with 4 lanes

**Project Type**: JSON API (web service)

**Performance Goals**: escalation in the inbox within 1 minute (SC-002, `default` lane, which `QueueLaneTest` requires for every notification);
overdue tasks within 15 minutes (SC-003)

**Constraints**: no notice delays or fails its triggering write (after-commit, queued);
one notice per recipient, channel and event (receipts); jobs under 360 s; hotel work inside
`runForHotel`

**Scale/Scope**: tens of staff per hotel and a 90-day inbox window; about 25 notice kinds,
2 new scheduled jobs, 1 prune job, 2 new endpoints, 1 changed endpoint

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

| Principle | Status | How |
|---|---|---|
| I. PMS is the system of record | Pass | Notices read PMS records and never change them |
| II. Preserve and evolve | Pass | Existing classes, receipts and the spec 035 inbox are extended, not replaced. Stored billing types are kept (`storedTypes()`). The response change is additive |
| III. Tenant isolation | Pass | Recipients come from `attachedToHotel` plus a delivery-time `accessibleHotelIds()` check. The inbox hides hotels the user no longer reaches. Scheduled jobs run per hotel in `runForHotel`. Isolation tests: another hotel's staff get nothing, and `?hotel_id=` of another account is empty |
| IV. Permission-based authorization | Pass | Recipients are chosen by `Permission`, through `User::permissions()`, not role names. There is no super admin route into hotel notices. The inbox and preferences endpoints are own-data endpoints: their authorization path is scoping every read and write to `$request->user()`, as the spec 035 inbox does, with no id of another user accepted (FR-030) |
| V. AI acts through tools | Pass | AI-raised events (escalation, AI tasks) notify through the same service. No new tool |
| VI. Auditability and observability | Pass | Fallback recipients and send failures are logged. Role and admin changes are already audited. N17 makes impersonation visible to the user |
| VII. Data integrity and idempotency | Pass | Unique receipts with `insertOrIgnore`, after-commit dispatch, and `deleteWhenMissingModels` |
| VIII. Tested at the domain boundary | Pass | Feature tests per trigger, recipient rule and preference. Invariant inventories are updated |
| IX. Spec-driven, incremental | Pass | Stories P1 to P3 can each ship on their own on top of the core (Phase A) |
| i18n: English and Arabic MUST | Pass | Every notice text ships in `lang/en/notifications.php` and `lang/ar/notifications.php`. Sending stays English (Clarifications 2026-12-06) until a user language setting exists |

Post-design re-check (after Phase 1): unchanged. The design adds no route outside the hotel
stack, no write that read-only accounts can't make except the preferences `PUT` (opted out
and listed), and no cross-tenant query.

## Project Structure

### Documentation (this feature)

```text
specs/037-staff-notifications/
├── plan.md
├── research.md            # R1–R10: catalogue, recipients, triggers, dedupe, inbox, retention, preferences
├── data-model.md          # NotificationKind table, receipts, preferences
├── quickstart.md          # test runs + 16 scenarios
├── contracts/
│   └── notifications-api.md
└── tasks.md               # /speckit-tasks
```

### Source Code (repository root)

```text
app/
├── Enums/NotificationKind.php                          # new: the catalogue (R1)
├── Services/Notifications/NotificationRecipients.php   # new: permission-based recipients + fallback (R2)
├── Services/Notifications/NotificationReceipts.php     # new: insertOrIgnore dedupe (R5)
├── Services/CreationNotificationService.php            # changed: admins() → NotificationRecipients; escalation → N1/N2
├── Notifications/Concerns/ChannelsByKind.php           # new: via() from kind + preference; retries; failure log
├── Notifications/Concerns/RoutedByKind.php             # new: uses ChannelsByKind; adds shouldSend recheck + toArray envelope (R2, R7)
├── Notifications/*.php                                 # 7 existing changed; ~13 new
├── Models/NotificationPreference.php                   # new
├── Models/NotificationReceipt.php                      # new
├── Http/Controllers/Core/NotificationController.php    # changed: kind/hotel filters, visibility
├── Http/Controllers/Core/NotificationPreferenceController.php   # new
├── Http/Requests/Core/UpdateNotificationPreferencesRequest.php  # new
├── Http/Resources/Core/NotificationResource.php        # changed: kind, hotel_id, link
├── Http/Resources/Core/NotificationPreferenceResource.php       # new
├── Jobs/NotifyOverdueTasksJob.php                      # new, every 15 min
├── Jobs/SendDailyNotificationSummariesJob.php          # new, hourly (08:00 local)
├── Jobs/PruneNotificationsJob.php                      # new, daily 04:45
└── (trigger call sites, research R6) GuestRequestService, TaskCommands, ReservationImportCompleter,
    Prepare/WriteReservationImportJob, SendReservationVoucherEmailJob, IndexKnowledgeDocumentJob,
    CreateAiInsightsJob, UserController, StaffRoleController, Superadmin\UserAdministration,
    Superadmin\Impersonation, Billing\Subscriptions, WhatsAppMessageService::send (N5 alert)

database/migrations/
├── 2026_12_06_000001_create_notification_receipts_table.php
├── 2026_12_06_000002_create_notification_preferences_table.php
└── 2026_12_06_000003_add_created_at_index_to_notifications_table.php

routes/api.php       # GET/PUT /notification-preferences
routes/console.php   # 3 schedule entries
lang/en/notifications.php, lang/ar/notifications.php   # titles and bodies, same keys in both

tests/Feature/
├── Core/NotificationControllerTest.php            # extended: filters, visibility, kind, link
├── Core/NotificationPreferenceControllerTest.php  # new
├── Core/NotificationRecipientsTest.php            # new: permission, hotel, suspension, fallback, recheck
├── Core/AccountSecurityNoticesTest.php            # new: N7, N15, N17
├── Core/PruneNotificationsTest.php                # new
├── Tasks/TaskOverdueNoticeTest.php, Tasks/TaskCompletedNoticeTest.php
├── Concierge/GuestEscalationNoticeTest.php        # N1, N2, N5 alert
├── ImportExport/ReservationImportNoticeTest.php   # N4, N9
├── Knowledge/KnowledgeDocumentNoticeTest.php      # N8, N10
├── Reservations/VoucherEmailFailedNoticeTest.php, Reservations/DailySummaryNoticeTest.php
├── AiPlatform/InsightsReadyNoticeTest.php
├── Billing/MonthlyStatementNoticeTest.php
└── existing tests of E1–E7 updated for new recipients and channels
tests/Inventory/entry_points.php   # 3 new jobs, 2 new routes
docs/notifications-api-documentation.md, docs/staff-roles-api-documentation.md, docs/latest-changes-2026-12-06.md
```

**Structure Decision**: The existing Laravel layout. Shared notice logic lives in
`app/Services/Notifications/` (it has many callers) and `app/Notifications/Concerns/`.
Controllers go in `Core/`, beside the spec 035 inbox.

## Delivery phases

| Phase | Content | Story |
|---|---|---|
| A. Core | `NotificationKind`, receipts and preferences tables and models, `NotificationRecipients`, `RoutedByKind`, inbox filters and visibility, resource fields | foundation |
| B. Existing notices | Rewire E1–E7 to kinds, permission recipients and inbox | US1, US3 |
| C. Escalation | N1, N2 from `GuestRequestService::escalate` | US2 |
| D. Failures | N3 job, N4, N6, N8, N5 platform alert | US4 |
| E. Preferences | `GET`/`PUT /notification-preferences`, inventories | US5 |
| F. Good to know | N9–N15, daily summaries job | US6 |
| G. Security | N7, N16, N17 | US7 |
| H. Retention and docs | Prune job; docs and latest-changes; inventories; frontend handoff | all |
| I. Finish | **Run `/simplify`** on the changed code, rerun the module tests, then `./vendor/bin/pint` and `composer test` | — |

## Complexity Tracking

| Violation | Why Needed | Simpler Alternative Rejected Because |
|---|---|---|
| `NotificationPreference` and `NotificationReceipt` without `SoftDeletes` | A preference is a setting overwritten in place. A receipt is a delivery marker, pruned after 90 days | Soft deletes would make the unique index ignore deleted rows (needing a partial index) and keep dead settings forever, with nothing to restore |
