# Implementation Plan: Settings Module — Account, Hotel and Personal Settings

**Branch**: `039-settings-module` | **Date**: 2026-12-09 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/039-settings-module/spec.md`

## Summary

One settings surface at three levels: account (owner), hotel (by section permission) and
personal (own). It is built on a code catalogue of sections and fields (`SettingsCatalog`)
and one resolver (`HotelSettings`).

- Inheritable values are JSON overrides on `hotel_groups.settings` (exists, unused) and a new
  `hotels.settings`.
- Hotel-only values (currency, timezone, operational defaults, inspection, guest memories)
  stay in their columns, so their readers do not change.
- Readers go through the resolver: proactive settings, the concierge prompt, guardrails, the
  notification traits and the locale.

On top of that structure, the plan adds these behaviors:

- **Daily AI message cap**: counted from existing `meter_events`. It is checked where the
  concierge answers and where proactive messages are sent, and handled at the cap like the
  existing credits-exhausted path: a holding message, an escalation, and no AI call.
- **Hotel credit limit**: a new `AiRefusedException` thrown in `AiCostContext::for()`. Usage
  is counted from `credit_entries`, and the alert levels become owner-chosen.
- **Notification settings**: enforced once in `RoutedByKind`/`ChannelsByKind` (kinds off,
  email defaults, quiet hours), and in `HasLocalePreference` for language.
- **Vouchers**: an automatic voucher email on first confirmation, through the extracted voucher
  request service.
- **Security**: password change, sessions with device data, TOTP two-factor with an
  enrollment-only token when the owner requires it, and login alerts.

## Technical Context

**Language/Version**: PHP 8.4, Laravel 13

**Primary Dependencies**:
- Sanctum: token abilities and the `TokenAuthenticated` event.
- Laravel Notifications: `database` and `mail`, with `HasLocalePreference`.
- `laravel/ai`: the concierge agent.
- New: `pragmarx/google2fa` (TOTP), P4 only.
- Pest 4.

**Storage**: PostgreSQL.
- New: `hotels.settings` jsonb, user personal and two-factor columns, device columns on
  `personal_access_tokens`, and a `user_devices` table.
- Derived, with no new tables: daily AI count from `meter_events`, hotel credit use from
  `credit_entries`, and notice dedupe from `notification_receipts`.

**Testing**: Pest feature tests against real Postgres, in `Core/`, `Concierge/`,
`Recommendations/`, `Billing/` and `Reservations/` ([quickstart.md](quickstart.md)).

**Target Platform**: Linux server, database queue with 4 lanes (2 GB host)

**Project Type**: JSON API (web service)

**Performance Goals**:
- A settings read is one query per level, on rows already loaded.
- The cap check is one indexed count per guest message (`meter_events (hotel_id, occurred_at)`).
- The hotel limit check is one indexed sum per AI run
  (`credit_entries (hotel_group_id, hotel_id, occurred_at)`), only for hotels that have a limit.

**Constraints**:
- `CreditsNeverBlockTest`: only `AiCostContext` and `ProactiveGuardrails` read `CreditBalances`.
- `not_impersonating` before binding on credential routes.
- No notice may fail a write.
- Jobs under 360 s, inside `runForHotel`.
- No provider cost shown to hotels.

**Scale/Scope**:
- 6 hotel sections, 6 account sections and a personal section, about 55 fields.
- 12 permissions and 6 notice kinds.
- About 22 endpoints, 6 migrations and 1 breaking change.

No NEEDS CLARIFICATION remains: research R1–R13 settles every open technical choice, and the
spec's clarification sessions settled the behavior.

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

| Principle | Status | How |
|---|---|---|
| I. PMS is the system of record | Pass | Settings configure behavior. No PMS record is written except the voucher email request, which goes through the existing flow (R10) |
| II. Preserve and evolve | Pass | `ProactiveSettings`, the voucher flow, the credits-exhausted path, `notification_receipts` and the notification traits are reused. Hotel-only columns stay. One documented breaking change on `PUT /api/hotel` (FR-007, R12), allowed because there is no production data |
| III. Tenant isolation | Pass | Hotel sections act on `resolveHotel()` only. No hotel id is accepted from the client, and credit limits are validated against the account's hotels. Jobs and listeners resolve settings inside `runForHotel`. Isolation test added (quickstart 6) |
| IV. Permission-based authorization | Pass, with a recorded rule change | 12 `Permission` cases are checked through `allows()` in `SettingsPolicy`, none in `employeeDefaults()`. Account and credit-budget writes use `isOwner()`, the existing owner rule for spend and admins. No super admin bypass. CLAUDE.md rule 4 is narrowed (Complexity Tracking) |
| V. AI acts through tools | Pass | Persona and hours only shape the prompt and the `EscalateToHumanTool` result. The cap and limit refuse before the AI runs. No tool gains power |
| VI. Auditability and observability | Pass | `settings_updated` with from/to on every write, plus two-factor and session events. Cap and limit stops are visible as notices, skip reasons and `AiRun::refused` |
| VII. Data integrity and idempotency | Pass | Notices are deduped through receipts. The auto voucher uses the unique `auto-confirmation` key. Settings writes are transactional. Recovery codes are single-use under a row lock |
| VIII. Tested at the domain boundary | Pass | 30 scenarios in quickstart. Permission dataset, isolation, the subscription inventory and impersonation coverage are updated |
| IX. Spec-driven, incremental | Pass | Phases A–E ship separately. P2–P4 each need only Phase A |
| AI measurement, usage and cost | Pass | The cap and limit use existing meter and ledger rows. Hotels see counts and credits, never provider cost |
| Notifications and jobs | Pass | 6 new kinds through `StaffNotices::deliver()` and `NotificationRecipients`. There are no new jobs: the cap and limit notices ride on existing sends |
| i18n: English and Arabic | Pass | Every new text ships in `lang/en` and `lang/ar`. Staff notices now follow the user's language (R8) |
| Security and privacy | Pass | The TOTP secret is encrypted and recovery codes are hashed. Two-factor attempts are rate-limited. Persona text is passed to the prompt as quoted data with length caps (R9). Device data is shown only to its owner |

**Post-design re-check (after Phase 1)**: unchanged. The design adds:

- No route outside the tenant group except `POST /login/two-factor`, which sits beside
  `/login` with `throttle:login`.
- No cross-tenant query.
- Read-only-account opt-outs only for personal and security writes, listed in the inventory.

## Project Structure

### Documentation (this feature)

```text
specs/039-settings-module/
├── plan.md
├── research.md          # R1–R13
├── data-model.md        # catalogue, migrations M1–M6, models, enums
├── quickstart.md        # test runs + 30 scenarios
├── contracts/
│   └── settings-api.md
└── tasks.md             # /speckit-tasks
```

### Source Code (repository root)

```text
app/
├── Support/Settings/SettingsCatalog.php, HotelSettings.php, AccountSettings.php      # new (R1, R2)
├── Services/Settings/SettingsWriter.php                                              # new: validate, apply, audit (R13)
├── Services/Concierge/DailyAiMessageCap.php                                          # new (R4)
├── Services/Billing/HotelCreditBudget.php                                            # new (R6)
├── Services/Billing/CreditAlerts.php, CreditLedger.php                               # changed: alert levels, afterSpend hook
├── Services/Notifications/NotificationChannels.php, NotificationRecipients.php       # new / changed: adminsAndOwner
├── Services/Vouchers/VoucherEmailRequests.php                                        # new, moved from the controller (R10)
├── Services/Auth/TwoFactor.php, LoginChallenge.php, DeviceRecognition.php            # new (R11)
├── Services/GuestRequestService.php                                                  # changed: handoff team
├── Services/Proactive/ProactiveGuardrails.php                                        # changed: cap + limit skips
├── Support/Ai/AiCostContext.php                                                      # changed: hotel limit refusal
├── Exceptions/HotelCreditLimitReachedException.php                                   # new
├── Jobs/ProcessInboundWhatsAppMessageJob.php                                         # changed: cap check, holding reply, afterSend
├── Jobs/SendProactiveMessageJob.php                                                  # changed: afterSend
├── Ai/Agents/GuestConciergeAgent.php, Ai/Tools/EscalateToHumanTool.php, GetHotelSettingsTool.php   # changed (R9)
├── Notifications/Concerns/ChannelsByKind.php, RoutedByKind.php                       # changed (R7, R8)
├── Notifications/AiCapNotification.php, HotelCreditLimitNotification.php,
│   LoginAlertNotification.php, TwoFactorResetNotification.php                        # new
├── Enums/Permission.php, NotificationKind.php, ProactiveSkipReason.php, ConciergeTone.php
├── Models/Hotel.php, User.php, UserDevice.php, PersonalAccessToken.php
├── Listeners/RecordTokenIp.php, ReservationVoucherAutoSend.php                       # new
├── Http/Middleware/EnsureTwoFactorEnrolled.php                                       # new, alias two_factor_enrolled
├── Http/Controllers/Core/HotelSettingsController.php, AccountSettingsController.php,
│   PersonalSettingsController.php, SettingsLogoController.php                        # new
├── Http/Controllers/Auth/PasswordController.php, SessionController.php,
│   TwoFactorController.php, TwoFactorLoginController.php                             # new
├── Http/Controllers/Auth/AuthenticatedSessionController.php                          # changed: challenge, device, enrollment token
├── Http/Controllers/Core/HotelController.php                                         # changed: refuses moved fields (R12)
├── Http/Controllers/Core/UserController.php                                          # changed: two-factor reset
├── Http/Controllers/Reservations/ReservationVoucherController.php                    # changed: uses VoucherEmailRequests
├── Http/Requests/Settings/*, Http/Requests/Auth/*                                    # new
├── Http/Resources/Settings/*, SessionResource.php, HotelResource.php, UserResource.php
└── Policies/SettingsPolicy.php                                                       # new

database/migrations/2026_12_09_000001 … 000006   # data-model.md
routes/api.php                                     # settings, security, /login/two-factor
bootstrap/app.php                                  # two_factor_enrolled alias + tenant group
lang/en|ar: settings.php (new), notifications.php, billing.php, concierge.php

tests/Feature/
├── Core/HotelSettingsControllerTest.php, AccountSettingsControllerTest.php, PersonalSettingsTest.php,
│   NotificationSettingsTest.php, StaffLanguageTest.php, PasswordChangeTest.php,
│   SessionManagementTest.php, TwoFactorTest.php, LoginAlertTest.php
├── Concierge/DailyAiMessageCapTest.php, ConciergePersonaTest.php
├── Recommendations/ProactiveSettingsTest.php     # changed: reads through settings
├── Billing/HotelCreditBudgetTest.php, CreditAlertLevelsTest.php
├── Reservations/VoucherAutoSendTest.php
├── existing tests writing moved fields through PUT /api/hotel → updated to the settings routes
└── Invariants/PermissionAuthorizationResourcesTest.php, TenantIsolationTest.php (datasets)
docs/settings-api-documentation.md (new), staff-roles, notifications, hotel, user-management,
latest-changes-2026-12-09.md; CLAUDE.md rule 4
```

**Structure Decision**: The existing Laravel layout. Settings resolution is
framework-adjacent and read by many callers, so it goes in `app/Support/Settings`. Writes and
the cap and limit logic are services. Controllers go in `Core/` (hotels, users, accounts per
CLAUDE.md) and `Auth/`. There are no new module test folders.

## Delivery phases

| Phase | Content | Story | Ships alone |
|---|---|---|---|
| A. Structure | M1–M2, catalogue, resolver, writer, audit, `SettingsPolicy` + 12 permissions; General and Operations sections; account `GET`/`PATCH`; moved fields refused on `PUT /api/hotel`; `Hotel::proactiveSettings()` through the resolver; docs + latest-changes | US1 | yes |
| B. AI concierge and documents | AI concierge section (persona, hours, handoff team, proactive, cap); `DailyAiMessageCap` in the inbound job and guardrails; holding reply; `ai_cap.*` kinds; prompt block; Invoice and Vouchers sections; `VoucherEmailRequests` extraction + auto-send listener | US2 | after A |
| C. Credit budget | `credit_budget` account section; `HotelCreditBudget`; refusal in `AiCostContext`; inbound and proactive handling; `credit_limit.*` kinds; owner alert levels in `CreditAlerts` | US2 | after A |
| D. Notifications and language | Hotel Notifications section; kinds off and email default in the traits; quiet hours; M3; `HasLocalePreference`; localized mail greeting; personal settings endpoint | US3 | after A |
| E. Security | M4–M6; password change; sessions + IP listener; two-factor (google2fa), challenge login, enrollment-only token + middleware; reset by admin/owner; login alert kinds | US4 | after A |
| F. Finish | **Run `/simplify`** on the changed code, rerun each touched module, then `./vendor/bin/pint` and `composer test`; frontend handoff (`/frontend-apply-changes`) | — | — |

## Complexity Tracking

| Violation | Why Needed | Simpler Alternative Rejected Because |
|---|---|---|
| CLAUDE.md access-control rule 4 lists "hotel settings" as admin-only; this feature gives hotel sections permission cases | The spec (FR-008) asks for per-section permissions so roles like a front-office manager can run their own section. None of the sections can raise access (R3) | Keeping them admin-only contradicts the user's explicit choice. The account, credit budget and security settings, which do control spend and access, stay owner/admin-only |
| `UserDevice` without `SoftDeletes` | A device marker is overwritten in place, like `NotificationPreference` | Soft deletes would keep stale fingerprints forever with nothing to restore, and complicate the unique index |
| Daily cap can overshoot by the turns in flight (R4) | Counting existing meter rows needs no counter table and no decrement on every failure path | A reserved counter row needs compensation in a 500-line job for a bound of a few messages per day |
