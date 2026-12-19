---

description: "Task list for the Free plan after the trial"
---

# Tasks: Free Plan After the Trial

**Input**: Design documents from `specs/044-free-plan/`

**Prerequisites**: [plan.md](plan.md), [spec.md](spec.md), [research.md](research.md), [data-model.md](data-model.md), [contracts/tenant-api.md](contracts/tenant-api.md), [contracts/superadmin-api.md](contracts/superadmin-api.md), [quickstart.md](quickstart.md)

**Tests**: Included. `CLAUDE.md` and the constitution require them; [quickstart.md](quickstart.md) lists the scenarios.

**Organization**: By user story in the spec's priority order. The migration, enums, plan terms and snapshot are foundational; each story then adds its behaviour.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: Can run in parallel (different files, no dependency on an unfinished task)
- **[Story]**: The user story in [spec.md](spec.md) this task belongs to

## Rules for every task

- Subscription changes run through `Subscriptions::locked()` and record `EventLogger::recordPlatform('billing.<verb>', …)` via `Subscriptions::audit()`.
- Only `CreditLedger` writes credit tables; only `BillingStanding` moves grace/suspension (do not touch it).
- AI refusals extend `AiRefusedException`; never catch it more narrowly than callers already do, except where a specific reply/status is wanted.
- Every new user-facing text goes in `lang/en` and `lang/ar`.
- Feature tests: `uses(RefreshDatabase::class)`, API key in `beforeEach`, records via `Model::create([...])`, time via `$this->travelTo()`, AI via `laravel/ai` fakes. Write each story's tests first and watch them fail.
- Existing tests build no Free plan, so trial end must still give `expired` there (no free fallback published). Do not edit an existing test only to make it pass.
- One test run at a time: `php artisan test tests/Feature/<Module> --parallel --processes=4`; several modules serially.

---

## Phase 1: Setup

- [X] T001 Create and switch to branch `044-free-plan` from `main`, carrying `specs/044-free-plan/` and `.specify/feature.json` (and the uncommitted spec 043 docs edit, per memory)
- [X] T002 Check `docker ps -a`: use `hospitality-postgres`; otherwise `docker compose -f .postgres/compose.yaml up -d`, never touching `pilot-postgres`. Run `composer test` for a baseline and report existing failures

---

## Phase 2: Foundational (blocks every story)

- [X] T003 Create migration `database/migrations/2026_12_19_000001_add_free_plan_terms.php`: `plans.is_free_fallback` boolean default false + partial unique index `plans_one_free_fallback` on `(is_free_fallback)` where `is_free_fallback` and `deleted_at is null`; `plan_versions.ai_features` jsonb not null default `["concierge","admin_advisor","insights","recommendations","proactive"]`, `plan_versions.max_hotels` and `max_rooms` unsigned int nullable; `subscriptions.trial_room_limit` unsigned int nullable
- [X] T004 [P] Create `app/Enums/AiFeature.php`: cases `CONCIERGE='concierge'`, `ADMIN_ADVISOR='admin_advisor'`, `INSIGHTS='insights'`, `RECOMMENDATIONS='recommendations'`, `PROACTIVE='proactive'`; `forAgent(AiAgentName): ?self` (CONCIERGE, TURN_SIGNAL, GUEST_MEMORY, KNOWLEDGE, DOCUMENT_VISION → CONCIERGE; ADMIN_ADVISOR; INSIGHTS; RECOMMENDATION → RECOMMENDATIONS; UNATTRIBUTED → null); `values(): list<string>`
- [X] T005 [P] Add `FREE = 'free'` to `app/Enums/SubscriptionState.php`: include in `renewing()` and `awaitsFirstPayment()`, exclude from `readOnly()` and `isPaying()`; update docblocks. Grep `app/` for every `SubscriptionState::` use and `match` on state (37 uses) and handle `FREE` where a match must be exhaustive
- [X] T006 [P] Add `MOVED_TO_FREE = 'moved_to_free'` to `app/Enums/BillingNoticeKind.php` and `NOT_IN_PLAN = 'not_in_plan'` to `app/Enums/PitchGate.php`
- [X] T007 Update `app/Models/PlanVersion.php` (`$fillable`/`$casts`: `ai_features` array, `max_hotels`/`max_rooms` integer), `app/Models/Plan.php` (`is_free_fallback` fillable, boolean cast; scope `freeFallback()` = offered + `is_free_fallback`), `app/Models/Subscription.php` (`trial_room_limit` integer cast; helpers `aiFeatures(): list<string>` (all when terms lack the key or state is trial), `maxHotels(): ?int`, `maxRooms(): ?int` reading trial limits on trial and `terms` otherwise, `isOnFree(): bool`)
- [X] T008 Update `app/Services/Billing/PlanCatalogue.php`: add `ai_features`, `max_hotels`, `max_rooms` to `VERSION_FIELDS`; `snapshot()` adds them plus `free` (plan's `is_free_fallback`); `assertValidVersion()` checks `ai_features` values are known `AiFeature` values with no duplicates and limits are null or ≥ 1; add `freeFallback(): ?PlanVersion` (current version of the published fallback plan) and `setFreeFallback(Plan, bool)` (refuse 422 unless every band `fee_minor` of the current version is 0; clear the mark on any other plan in the same transaction; record `billing.plan_free_fallback_set`)
- [X] T009 Update `app/Http/Requests/Superadmin/Billing/PlanVersionRequest.php` (`ai_features` array, each `in:` AiFeature values, `distinct`; `max_hotels`/`max_rooms` `nullable|integer|min:1`), the plan update request (`is_free_fallback` boolean), `app/Http/Controllers/Superadmin/PlanController.php` (`update` calls `setFreeFallback()` when present), `app/Http/Resources/Billing/PlanResource.php` (+ `is_free`, `ai_features`, `max_hotels`, `max_rooms`)
- [X] T010 [P] Test in a new file `tests/Feature/Billing/FreePlanCatalogueTest.php`: versions store and copy the new fields; invalid feature or limit 0 is 422; only one fallback plan; fallback refused with a non-zero fee; paid plans default to all features and no limits (FR-001–FR-004)
- [X] T011 Add the Free plan to `database/seeders/BillingSeeder.php`: code `free`, name `Free`, 100 credits, one band `0..null` fee 0, `ai_features` `["concierge"]`, `max_hotels` 1, `max_rooms` 30, published and marked as fallback

**Checkpoint**: `php artisan test tests/Feature/Billing --parallel --processes=4` green.

---

## Phase 3: User Story 1 – The trial ends and the hotel keeps working (P1) 🎯 MVP

**Goal**: An unpaid trial moves to Free and keeps writing, with a monthly allowance and no orders.

**Independent test**: Trial past its end with Free published → `AdvanceSubscriptionsJob` → state `free`, writes succeed, 100 credits, no order.

- [X] T012 [P] [US1] Test `tests/Feature/Billing/FreePlanTransitionTest.php`: trial end → `free` (plan version, terms snapshot, period with `order_id` null, `PLAN_PERIOD` grant of 100, trial grant expired `trial_converted`, `billing.moved_to_free` with `cause: trial_ended`, owner notice `moved_to_free` and **no** "trial ended" reminder); with no fallback → `expired` plus the "trial ended" reminder; pending unpaid choice kept and still payable; extended trial moves only at the new end; the 3-day reminder text mentions Free when a fallback is published (FR-020)
- [X] T013 [P] [US1] Test `tests/Feature/Billing/FreePlanRenewalTest.php`: a Free month ending starts a new period with a new grant and no order, and sends the monthly statement; never `grace`; a newer published version of the account's own Free plan applies at the next month (SC-005); marking a different plan as fallback, or unmarking/retiring the account's plan, leaves the account on its current version; writes (reservation, check-in, task) succeed in `free` (`subscription_active` passes)
- [X] T014 [US1] Add `Subscriptions::moveToFree(Subscription $subscription, string $cause): Subscription` in `app/Services/Billing/Subscriptions.php` per [R2](research.md#r2-where-the-move-happens): no fallback → `expire()` (the over-limit fallback to `expire()` for cancellations is added in T035, US4); for a cancellation, the cause is `owner_downgrade` when `scheduled_plan_version_id` is a version of the fallback plan, else `cancellation_ended`; else under lock set `state` FREE, `plan_version_id`, `terms`, `has_custom_terms` false, `period_anchor_at` now, clear cancel and scheduled fields, keep `pending_*`; start a period; dispatch `SubscriptionPeriodStarted(..., activation: true)`; audit `moved_to_free` with cause; `StaffNotices` billing-standing notice `MOVED_TO_FREE`
- [X] T015 [US1] In `startPeriod()` (`app/Services/Billing/Subscriptions.php`) create no order when the subscription is `free` (leave `order_id` null). In `renew()`, for `free`, apply the subscription's **own** plan's current version first when that plan is still published and its `current_version_id` differs from `plan_version_id` (snapshot, audit `plan_version_applied`); never look up the fallback mark here ([R3](research.md#r3-no-orders-for-free)). Keep `StaffNotices::periodClosed()` for Free renewals
- [X] T016 [US1] In `app/Jobs/Billing/AdvanceSubscriptionsJob.php` call `moveToFree($subscription, 'trial_ended')` instead of `expire()` for ended trials, sending the `ended` reminder only when the result is `expired` (`moved_to_free` replaces it otherwise), and `moveToFree($subscription, 'cancellation_ended')` for cancelled subscriptions past their period end (moveToFree turns it into `owner_downgrade` per T014)
- [X] T017 [US1] Notices: add the `moved_to_free` text (what is kept, what is lost, how to upgrade) to the billing-standing notification and `lang/en`, `lang/ar`; update the trial-ending notification text to say the account moves to Free when `PlanCatalogue::freeFallback()` exists (FR-019, FR-020)
- [X] T018 [US1] `app/Http/Resources/Billing/SubscriptionResource.php` and `app/Http/Resources/Superadmin/Billing/SubscriptionResource.php`: expose `state: free`, `plan.is_free`, `ai_features`, `limits` (`hotels`/`rooms` with `max` and `current`) per [contracts/tenant-api.md](contracts/tenant-api.md)

**Checkpoint**: US1 tests green; Billing module green.

---

## Phase 4: User Story 2 – AI outside Free is refused clearly (P1)

**Goal**: Features not in the plan are refused before any model call, spend nothing, and say `not_in_plan`.

**Independent test**: Free account → advisor and insights `402 not_in_plan`, no debit; guest message answered without a pitch.

- [X] T019 [P] [US2] Test `tests/Feature/AiPlatform/FeatureNotInPlanTest.php`: advisor chat `402 {reason: not_in_plan, feature: admin_advisor}`, AI run refused `not_in_plan`, no credit entry; insights store and `POST /api/reservation/{reservation}/recommendations` → `402 not_in_plan` with no job queued; trial and paid accounts unaffected; after upgrade the advisor works
- [X] T020 [P] [US2] Test `tests/Feature/Concierge/FreePlanConciergeTest.php`: Free account guest message → reply, credits debited, pitch blocked with gate `not_in_plan`; at 0 credits the existing credits-exhausted reply; admin advisor turn over WhatsApp → fixed "not in your plan" reply
- [X] T021 [P] [US2] Test `tests/Feature/Recommendations/FreePlanProactiveTest.php`: `EvaluateProactiveTriggersJob` sends nothing for a Free account's hotel and still sends for a paid one
- [X] T022 [P] [US2] Create `app/Exceptions/FeatureNotInPlanException.php` extending `AiRefusedException`: constructor `(HotelGroup $account, AiFeature $feature)`, `reason()` `not_in_plan`, `publicMessage()` `__('billing.not_in_plan')` (en/ar)
- [X] T023 [US2] In `app/Support/Ai/AiCostContext.php` (outermost context only), read the subscription once (`state`, `terms`) for both the read-only check and a new plan check: `AiFeature::forAgent($agent)` not in `$subscription->aiFeatures()` → `AiRun::refused(..., 'not_in_plan')` and throw `FeatureNotInPlanException`. Place it after the read-only check and before the credit check; update the `@throws` docblock. Do not read the credit balance here (CreditsNeverBlockTest)
- [X] T024 [US2] `app/Http/Controllers/AiPlatform/AiAdvisorController.php`: catch `FeatureNotInPlanException` before `AiRefusedException` → `apiResponse($e->publicMessage(), 402, ['reason' => 'not_in_plan', 'feature' => $e->feature->value])`
- [X] T025 [US2] Up-front checks returning the same `402` in `app/Http/Controllers/AiPlatform/AiInsightsController.php::store` and `app/Http/Controllers/Recommendations/RecommendationController.php::generate`, through a small helper on `Subscription` (e.g. `includesAiFeature(AiFeature)`) so no job is queued
- [X] T026 [US2] `app/Services/Pitching/PitchEligibilityService.php::evaluateCheapGates()`: block with `PitchGate::NOT_IN_PLAN` when the hotel's account plan lacks `recommendations` (FR-011)
- [X] T027 [US2] `app/Jobs/EvaluateProactiveTriggersJob.php`: exclude hotels whose account subscription lacks `proactive` (filter after the read-only filter; trial and terms without the key keep it) (FR-012)
- [X] T028 [US2] `app/Jobs/ProcessInboundWhatsAppMessageJob.php`: catch `FeatureNotInPlanException` for admin-advisor turns and reply with the fixed "not in your plan" text (en/ar per the user's language as other fixed replies do)

**Checkpoint**: AiPlatform, Concierge, Recommendations, Billing green (serially).

---

## Phase 5: User Story 3 – Upgrading from Free and going back (P2)

**Goal**: Free → paid is a first payment; paid → Free happens at period end.

**Independent test**: Free → choose Pro → pay → `active`; Pro → choose Free → `202`, cancelled, then `free` at period end.

- [X] T029 [P] [US3] Test `tests/Feature/Billing/FreePlanChangeTest.php`: Free → paid `201` first order, unchanged until paid, then `active` with Pro credits and the Free period grant expired (`plan_started`); active → Free `202`, `cancel_at_period_end`, moves to `free` at period end (`cause: owner_downgrade`); a plain cancel moves with `cause: cancellation_ended`; downgrade then `resume()` stays on the paid plan and clears the scheduled Free version; trial → Free `422 free_starts_after_trial`; free → Free `422 same_plan`; grace → Free `409 overdue_orders`; Free account buys a top-up (`201`)
- [X] T030 [US3] `app/Http/Controllers/Billing/SubscriptionController.php::choose`: when the chosen version's plan is the fallback — trial → 422 `free_starts_after_trial`; free → `same_plan`; active → `Subscriptions::cancel()` and, in the same lock, set `scheduled_plan_version_id` to the free version (records the downgrade intent, [R4](research.md#r4-leaving-free)); answer `202` "Moves to Free at the end of the paid period." (the over-limit refusal is added in T035, US4). Make `Subscriptions::resume()` clear `scheduled_plan_version_id`. The `free` state already takes the `awaitsFirstPayment()` branch for paid plans
- [X] T031 [US3] `Subscriptions::activate()` in `app/Services/Billing/Subscriptions.php`: when the subscription was `free`, expire the open Free period's grant (`period:{current_period_id}`) through `CreditLedger::expire(..., 'plan_started')` after the new period's grant; audit `activated` with `from: free`
- [X] T032 [US3] Confirm `TopupController` accepts `free` (via `renews()`) and `Subscriptions::hotelJoined()` charges nothing in `free`; add lang keys `billing.free_starts_after_trial`

**Checkpoint**: Billing green.

---

## Phase 6: User Story 4 – Free's limits (P2)

**Goal**: Trial and Free cannot exceed 1 hotel / 30 rooms; paid accounts over the limits cannot go to Free.

**Independent test**: Free with 30 rooms → add room `422 plan_limit`; upgrade → accepted.

- [X] T033 [P] [US4] Test `tests/Feature/Billing/PlanLimitsTest.php`: room limit on trial (copied from Free at trial start) and on Free; `POST /api/room`, `POST /api/hotel-setup` (whole batch refused), advisor `CreateRoomTool`; hotel limit via super admin hotel creation (`trial_hotel_limit` on trial, `plan_limit` on Free); deleting rooms frees the limit; limits lowered below the current count leave existing rooms usable (FR-015b); paid without limits unaffected; another account's rooms never count (isolation); active Pro with 45 rooms → choose Free `422 plan_limit`; cancelled Pro with 45 rooms at period end → `expired`, not `free` (FR-015a)
- [X] T034 [P] [US4] Test `tests/Feature/ImportExport/ImportPlanLimitTest.php`: an import row that needs a new room past the limit fails with row error `plan_limit`; rows using existing rooms import
- [X] T035 [US4] Create `app/Services/Billing/PlanLimits.php` replacing `TrialLimits` (delete it; update `app/Services/Superadmin/HotelAdministration.php`): `assertCanAddHotel(HotelGroup)` and `assertCanAddRooms(Hotel, int $count)` under the account row lock, using `Subscription::maxHotels()/maxRooms()`; rooms counted across the account's non-deleted rooms; `BillingRuleException(__('billing.plan_limit'), 422, 'plan_limit', ['limit' => 'rooms'|'hotels', 'max' => …, 'current' => …])`, keeping `trial_hotel_limit` for hotels on trial; `fits(HotelGroup, array $terms): bool`. Then wire FR-015a: in `Subscriptions::moveToFree()` a cancellation whose account does not fit the free version's terms calls `expire()` instead; in `SubscriptionController::choose` (active → Free) refuse with 422 `plan_limit` when it does not fit
- [X] T036 [US4] Call `assertCanAddRooms()` in `app/Http/Controllers/Rooms/RoomController.php::store` (1), `app/Ai/Tools/CreateRoomTool.php` (1, returning the refusal text to the agent), `app/Services/HotelSetupService.php::applyLocked` (planned room count) and `app/Support/Import/Reservations/ReservationImportWriter.php::rooms()` (before `Room::create`, mapping the refusal to row error `plan_limit`)
- [X] T037 [US4] `Subscriptions::startTrial()`: copy the fallback's `max_hotels`/`max_rooms` into `trial_hotel_limit`/`trial_room_limit` (config hotel limit and null rooms when none). Extend the super admin trial-limit endpoint (`AccountSubscriptionController::updateTrialHotelLimit` + request) to accept `room_limit` (nullable integer ≥ 1), audited like the hotel limit
- [X] T038 [US4] Update `tests/Feature/Billing/TrialHotelLimitTest.php` only where it names `TrialLimits` directly (class rename), keeping its assertions

**Checkpoint**: Billing, Rooms, ImportExport, Core, Superadmin green (serially).

---

## Phase 7: User Story 5 – The super admin sets Free's terms (P3)

**Goal**: Free is configured like any plan; accounts on Free are visible.

**Independent test**: Publish Free v2 with 80 credits → next Free month grants 80; dashboard counts `free`.

- [X] T039 [P] [US5] Test `tests/Feature/Superadmin/FreePlanAdminTest.php`: create/version/publish a plan with the new fields and fallback mark via the super admin routes; account list `state=free` filter; dashboard/account counts list `free` separately from trial and paying; the dashboard reports upgrades from Free in a period (SC-006)
- [X] T040 [US5] `app/Http/Resources/Superadmin/…` plan and account resources and `Superadmin\DashboardController` / account listing: include `free` in state counts and filters (check each place that enumerates states); add `upgraded_from_free` to the dashboard's billing figures, counted from `billing.activated` platform events with context `from: free` in the requested period (SC-006); update `docs/superadmin-dashboard-api-documentation.md`

**Checkpoint**: Superadmin green.

---

## Phase 8: Polish & cross-cutting

- [X] T041 [P] Docs: `docs/subscriptions-api-documentation.md` (state `free`, `limits`, `ai_features`, choose rules, `plan_limit`, `not_in_plan`), `docs/superadmin-billing-api-documentation.md` (new version fields, fallback mark, room limit), `docs/credits-api-documentation.md` (Free allowance, Free grant expiring on upgrade), `docs/notifications-api-documentation.md` (`moved_to_free`), and `docs/latest-changes-2026-12-19.md` (frontend: new state, reasons, upgrade prompts)
- [X] T042 [P] Entry points: confirm no new route, job or AI tool; `tests/Inventory/` unchanged. Run `SubscriptionRouteInventoryTest`, `CreditsNeverBlockTest`, `CrossTenantRouteTest` unchanged
- [X] T043 Run the `/simplify` skill on the change
- [X] T044 `./vendor/bin/pint`, then `composer test`; fix failures inside the changed modules, report others
- [X] T045 Update `spec.md` status and mark tasks done; offer the frontend handoff (`/frontend-apply-changes`)

---

## Dependencies

- Phase 2 blocks all stories.
- US1 (Phase 3) before US3 (moveToFree is reused by the downgrade path) and before US4 (T035 adds the over-limit rules to `moveToFree()` and `choose`). No task calls `PlanLimits` before T035 creates it.
- US2 depends only on Phase 2 (terms with `ai_features`) and can run beside US1.
- US4 depends on Phase 2; T037 needs T008's `freeFallback()`.
- US5 depends on Phase 2 and T015 (version follow-up).

## Parallel examples

- Phase 2: T004, T005, T006 together; T010 beside T009.
- US1: T012 and T013 together, then T014 → T015 → T016.
- US2: T019, T020, T021, T022 together; then T023 → T024–T028.
- US4: T033 and T034 together; then T035 → T036, T037.

## Implementation strategy

1. **MVP**: Phases 1–3 (US1). Trials end on Free; operations continue. Ship-able alone (Free still has every AI feature until US2).
2. Add US2 (what Free means), then US3 and US4 together, then US5.
3. Polish, `/simplify`, pint, `composer test`; commit only when asked.

## As built (2026-12-19)

- Analysis C1 applied: a plan marked as the Free plan refuses any version with a fee (`PlanCatalogue::assertFreeWhenFallback`), so Free accounts can never follow a priced version.
- `/simplify`: Free accounts follow their plan's newest version through the existing `migrate_to_plan_version_id` path, set when a Free version is published (no `followFreePlan`); `Subscriptions::switchToFree()` serves both the owner and super admin routes; `FeatureNotInPlanException::render()` builds the one `402 not_in_plan` body; `PlanLimits` has one breach check; `Room::ofAccount()` is shared with the rooms meter; `BillingStandingNotification::toAccount()` sends both billing-standing notices.
- Super admin assigning the Free plan (`POST /api/superadmin/accounts/{account}/subscription/plan`) moves the account now (trial/expired) or at period end (active), cause `super_admin`.
- `composer test`: 4739 passed (baseline 4690).

### Code-review fixes (2026-12-19)

- Proactive messages scheduled before a move to Free are skipped at send time (`ProactiveSkipReason::NOT_IN_PLAN` in `ProactiveGuardrails`).
- `moveToFree` decides everything on the locked row: only trial, expired or (for `cancellation_ended`) cancelled subscriptions move; Free is a no-op; a resumed or paid subscription is left alone.
- The automatic moves (`trial_ended`, `cancellation_ended`) expire instead when no Free plan is published, the account is over its limits, or an order is overdue (FR-007).
- A hotel moved into or restored in an account counts its rooms (`PlanLimits::assertCanAddHotel($account, $rooms)`).
- Limits are checked on every plan change (`Subscriptions::choose`, `activate` with a version, `PlanChanges::change`); version migrations (super admin and Free follow-up) skip accounts over the target's limits.
- `CreateRoomTool` checks the limit and creates the room in one transaction (no concurrency test: not practical in the suite).
- `migrateSubscribers` refuses a migration between the Free plan and a paid plan.
