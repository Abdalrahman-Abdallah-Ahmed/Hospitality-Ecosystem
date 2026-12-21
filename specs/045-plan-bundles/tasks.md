---

description: "Task list for plans as bundles"
---

# Tasks: Plans as Bundles

**Input**: Design documents from `specs/045-plan-bundles/`

**Prerequisites**: [plan.md](plan.md), [spec.md](spec.md), [research.md](research.md), [data-model.md](data-model.md), [contracts/tenant-api.md](contracts/tenant-api.md), [contracts/superadmin-api.md](contracts/superadmin-api.md), [quickstart.md](quickstart.md)

**Tests**: Included. `CLAUDE.md` and the constitution require them; [quickstart.md](quickstart.md) numbers the scenarios (Q1–Q16) the tests must prove.

**Organization**: Dropping the bands breaks every billing path at once, so the swap to one price is foundational. The stories then add per-hotel limits, the change rules and the super admin side.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: Can run in parallel (different files, no dependency on an unfinished task)
- **[Story]**: The user story in [spec.md](spec.md) this task belongs to

## Rules for every task

- Subscription changes run through `Subscriptions::locked()` and record through `Subscriptions::audit()`.
- Every limit check goes through `PlanLimits`. No other class counts hotels or rooms for a limit.
- Prices are integers in minor units. Never floats.
- New texts go in `lang/en` and `lang/ar`.
- Write each story's new tests first and watch them fail.
- An existing test changes only where it asserts bands, `max_rooms`, order-line fields or `hotel_added`, which this spec replaces. Never edit an invariant test only to make it pass.
- **One test run at a time** on this machine: parallel runs share the worker databases. Use `php artisan test tests/Feature/<Module> --parallel --processes=4`, and a single file while working on it.
- Never run `migrate:fresh` on the development database. The tests use their own.

---

## Phase 1: Setup

- [X] T001 Confirm the branch is `045-plan-bundles` and that `hospitality-postgres` is running (`docker ps`). Never touch `pilot-postgres`. The baseline is spec 044's run on commit `601b3d9` (4,747 passed); do not repeat it

---

## Phase 2: Foundational — one price instead of bands (blocks every story)

- [X] T002 Create `database/migrations/2026_12_21_000001_reshape_plans_as_bundles.php` per [data-model.md](data-model.md), converting existing rows as in [R11](research.md#r11-existing-rows-are-converted-in-place). `plan_versions`: add `price_minor` bigint, fill it from the first band, make it not null, drop `bands`, rename `max_rooms` to `max_rooms_per_hotel`. `subscriptions.terms`, `subscriptions.pending_terms` and `subscription_periods.terms`: add `price_minor` and `plan_name`, rename the room limit, drop `bands`. `order_lines`: add `plan_name` string, `plan_version` unsigned int and `from_plan_name` string nullable, fill the first two, then drop `hotel_id`, `hotel_name`, `room_count`, `band_min_rooms`, `band_max_rooms`. Write a working `down()` (one open band at the price). It must never stop on existing data: the deploy workflow runs it unattended
- [X] T003 [P] `app/Models/PlanVersion.php`: replace `bands` with `price_minor` (integer cast) and `max_rooms` with `max_rooms_per_hotel` in `$fillable`/`$casts`; delete `bandFor()` and `assertValidBands()`; update the class docblock
- [X] T004 [P] `app/Models/OrderLine.php`: the new `$fillable`/`$casts` (`plan_name`, `plan_version` integer, `from_plan_name`, `fee_minor`, proration, `net_minor`); docblock: one plan's price for a period, or the price difference of an upgrade
- [X] T005 [P] `app/Models/Subscription.php`: `maxRooms()` becomes `maxRoomsPerHotel()`, reading `trial_room_limit` on a trial and `terms.max_rooms_per_hotel` otherwise
- [X] T006 `app/Services/Billing/PlanCatalogue.php`: `VERSION_FIELDS` and `NULLABLE_FIELDS` use `price_minor` and `max_rooms_per_hotel`; `snapshot()` returns `plan_name`, `price_minor`, `max_hotels`, `max_rooms_per_hotel` in place of `bands`/`max_rooms`; `assertValidVersion()` requires `price_minor` to be an "Integer ≥ 0" and each limit "Integer ≥ 1, or null for unlimited"; `assertFreeWhenFallback()` takes the price and refuses anything but 0; `scheduleMigration()` reads the new limit name
- [X] T007 `app/Services/Billing/Orders.php` ([R4](research.md#r4-orders-have-one-plan-line), [R5](research.md#r5-no-charge-for-an-added-hotel)): one `line(array $terms, int $feeMinor, int $num, int $den, ?string $fromPlan = null)`; `forPeriod()` and `forFirstPeriod()` make one line at `terms.price_minor`, proration 1/1; `forUpgrade()` makes one line at new − old `price_minor` with `from_plan_name`, prorated by `remaining()`. Delete `forHotelAdded()`, `costsMore()`, `linesFor()`, `hotelsWithRooms()`, `roomCounts()` and unused imports; update the class docblock
- [X] T008 [P] `app/Enums/OrderKind.php`: mark `HOTEL_ADDED` as no longer created, kept for orders already made; `fallsDue()` still includes it
- [X] T009 `app/Services/Billing/PlanChanges.php`: an upgrade is `$newTerms['price_minor'] > $subscription->terms['price_minor']`; anything else is scheduled (or switched now for a super admin). Update the docblock
- [X] T010 `app/Services/Billing/Subscriptions.php` and `app/Services/Superadmin/HotelAdministration.php`: delete `hotelJoined()` and its three calls (and the `$subscriptions` dependency if nothing else uses it); `startTrial()` copies `$free?->max_rooms_per_hotel` into `trial_room_limit` (a missed rename here reads silently as "no limit"); the `moved_to_free` facts use `max_rooms_per_hotel`. `app/Services/Billing/PlanLimits.php`: read `maxRoomsPerHotel()` and `max_rooms_per_hotel`, still counting the account until US1 and US2
- [X] T011 Custom terms move off bands with the rest: `PlanCatalogue::snapshot()` reads custom `price_minor` and `included_credits`; `Subscriptions::setCustomTerms()` drops the band check; `app/Http/Requests/Superadmin/Billing/SubscriptionChangeRequest.php` takes `price_minor` integer ≥ 0 and prohibits `bands`; `app/Http/Controllers/Superadmin/AccountSubscriptionController.php::setCustomTerms()` passes `price_minor` and `included_credits`. The custom limits come in US4
- [X] T012 [P] `app/Http/Requests/Superadmin/Billing/PlanVersionRequest.php`: `price_minor` "Integer ≥ 0. Required on create"; `max_rooms_per_hotel` nullable integer ≥ 1; `bands` and `max_rooms` are `prohibited`. `app/Http/Controllers/Superadmin/PlanController.php`: `detail()` returns the new fields
- [X] T013 [P] Resources: `app/Http/Resources/Billing/SubscriptionResource.php` (`publicTerms()`), `PlanResource.php` and `OrderResource.php` (`plan_name`, `plan_version`, `from_plan_name`, `fee_minor`, `proration`, `net_minor`) per [tenant-api.md](contracts/tenant-api.md)
- [X] T014 `database/seeders/BillingSeeder.php`: the four seeded plans of [data-model.md](data-model.md#seeded-plans); `config/billing.php`: fix the comment that mentions room-count bands
- [X] T015 `tests/Pest.php`: `blPlan(string $code, int $price = 100_000, int $credits = 1000, string $currency = 'EGP', ?int $maxHotels = null, ?int $maxRooms = null)`; `blFreePlan()` uses `price_minor` 0 and `max_rooms_per_hotel`. Update the callers that pass fee arrays: `tests/Feature/AiPlatform/AiCostAttributionTest.php`, `tests/Feature/Invariants/CostVisibilityTest.php` (fixture only, no assertion), and in `tests/Feature/Billing/`: `CancellationTest`, `CreditGrantTest`, `CustomTermsTest`, `PlanCatalogueTest`, `PlanChangeTest`, `PlanChoiceTest`, `SubscriptionAuditTest`, `SubscriptionRevenueTest`
- [X] T016 Tests that describe bands, in `tests/Feature/Billing/`: `BillingFoundationTest` (replace the band rules with the price and limit rules), `FreePlanCatalogueTest` and `FreePlanRenewalTest` (new fields), `SubscriptionLifecycleJobTest` (one plan line; drop the band-crossing test, and turn the added-hotel charge test into "adding a hotel makes no order", Q9); also `tests/Feature/Superadmin/FreePlanAdminTest.php`. In `PlanLimitsTest.php`, assert that a new trial takes the Free plan's rooms-per-hotel limit
- [X] T017 Test in a new file `tests/Feature/Billing/PlanBundleMigrationTest.php`: run the migration's `down()`, insert an old-shape plan, subscription, period, pending choice and order lines (one order of kind `hotel_added`), run `up()`, and check Q17: the price, the converted terms, every line's net and each order's total unchanged, and the old order still payable

**Checkpoint**: `grep -rnE "bandFor|assertValidBands|hotelJoined|forHotelAdded|maxRooms\(" app tests` finds nothing, and `bands` remains only in the two request classes that prohibit it, the migrations and their test. Billing and Superadmin green: room limits still count the whole account here, under the new name.

---

## Phase 3: User Story 1 – Compare and choose a bundle (P1) 🎯 MVP

**Goal**: An owner reads each plan as a bundle and pays its one price.

**Independent test**: Two published plans list price, limits, credits and features with no bands; choosing one creates a first order for exactly its price.

- [X] T018 [US1] Test in a new file `tests/Feature/Billing/PlanBundleTest.php`: the plan list shape without `bands` (Q1); an account with 2 hotels of 20 rooms (trial hotel limit raised) choosing a 3 × 30 plan gets one line at the plan's price (Q2); a hotel of 45 rooms refused by a 30-room plan with `limit: rooms` and that hotel named (Q3); 4 hotels refused by a 3-hotel plan with `limit: hotels` and `hotel: null` (Q4); with several hotels over, the fullest is named; another account's hotels are never counted or named (Q16); a super admin assigning a plan the account does not fit gets the same `422` (Q20)
- [X] T019 [US1] `app/Services/Billing/PlanLimits.php` ([R3](research.md#r3-how-a-hotel-is-checked)): `breachOf(HotelGroup $account, PlanVersion $version): ?array` returning `{ limit, max, current, hotel }`. It checks the hotel count first, then the fullest live hotel by one grouped query over the account. `assertFits()` and `fits()` use it. Update `plan_limit_hotels` and `plan_limit_rooms` (`:hotel`, `:max`) in `lang/en/billing.php` and `lang/ar/billing.php`

**Checkpoint**: `PlanBundleTest` green.

---

## Phase 4: User Story 2 – Rooms per hotel are limited (P1)

**Goal**: Each hotel fills up on its own, on every way of adding a room.

**Independent test**: On 30 rooms per hotel, a hotel with 30 rooms refuses one more while the account's other hotel with 10 accepts it.

- [X] T020 [P] [US2] Rewrite `tests/Feature/Billing/PlanLimitsTest.php` for the per-hotel rule: Q5; room form, setup wizard and advisor tool each refused with the hotel's count (Q6); a trial and Free at 30 rooms refused; a hotel of 45 rooms moved in or restored on a 30-room plan refused and named, a smaller one accepted (Q7); existing rooms usable after a limit is lowered; `limits` lists each hotel's rooms
- [X] T021 [P] [US2] Update `tests/Feature/ImportExport/ImportPlanLimitTest.php`: the count is the importing hotel's own, and a second full hotel in the account does not matter
- [X] T022 [US2] `app/Services/Billing/PlanLimits.php`: `assertCanAddRooms()` counts that hotel only and names it; `assertCanAddHotel(HotelGroup $account, ?Hotel $joining = null)` checks the hotel count, then the joining hotel's own rooms (it may be soft-deleted); a trial's hotel refusal keeps the reason `trial_hotel_limit` and now carries `limit`, `max`, `current` and `hotel: null` too (FR-015; assert it in `tests/Feature/Billing/TrialHotelLimitTest.php`). Keep the account row lock before every count
- [X] T023 [US2] `app/Services/Billing/PlanLimits.php::usage()`: `hotels: {max, current}` and `rooms_per_hotel: {max, hotels: [{id, name, current}]}` ordered by name, zero-room hotels included, from the same grouped query
- [X] T024 [US2] `app/Services/Superadmin/HotelAdministration.php`: pass the trashed or moving hotel to `assertCanAddHotel()` and delete `roomsOf()`. `app/Support/Import/Reservations/ReservationImportWriter.php`: the rejection reads "the plan allows at most N rooms per hotel"

**Checkpoint**: Billing, then Rooms, ImportExport, Superadmin and Core green, one after another.

---

## Phase 5: User Story 3 – Upgrading, downgrading and growing (P2)

**Goal**: A bigger bundle applies now for the price difference; a smaller one waits and applies only if it still fits.

**Independent test**: Upgrade mid-month: an order for the prorated difference, new credits, and a second hotel added at no charge.

- [X] T025 [P] [US3] Test `tests/Feature/Billing/PlanChangeTest.php`: an upgrade halfway costs half the difference, with `from_plan_name`, and grants the credit difference (Q8); an equal price is scheduled. `tests/Feature/Billing/SubscriptionLifecycleJobTest.php`: a renewal with 3 hotels makes one line at the plan's price (Q10)
- [X] T026 [P] [US3] Test in a new file `tests/Feature/Billing/OutgrownPlanTest.php`: a scheduled smaller plan that no longer fits is dropped, the current plan renews at its price (custom terms kept), and the owner gets `change_dropped` naming the limit and hotel, once (Q11); one that fits still applies; the same through `restartPeriod()`; Free chosen then outgrown → `expired`, no new order, `free_not_fitting` (Q12); an account that owes an order gets no `free_not_fitting`; a migration outgrown before renewal keeps the current version without a notice, and a scheduled change behind it is still tried (Q13); an admin attached to one hotel gets the notice about another hotel without its name or count, by mail and in the inbox, while the owner sees both (Q18); a choice outgrown before payment still starts, then refuses a room (Q19)
- [X] T027 [US3] `app/Enums/BillingNoticeKind.php`: add `CHANGE_DROPPED = 'change_dropped'` and `FREE_NOT_FITTING = 'free_not_fitting'`. `app/Notifications/BillingStandingNotification.php`: when the facts hold a breach, build the body from the hotels or the rooms sentence with `:plan`, `:max`, `:current`, `:hotel`. In `toMail()` and `toArray()`, drop `hotel` and `current` and use the unnamed sentence when the recipient's `accessibleHotelIds()` is not null and does not include that hotel. Texts in `lang/en/billing.php` and `lang/ar/billing.php` ([R9](research.md#r9-notices-that-name-the-limit))
- [X] T028 [US3] `app/Services/Billing/Subscriptions.php::applyPendingVersion()` ([R7](research.md#r7-a-scheduled-plan-that-no-longer-fits)): try `migrate_to_plan_version_id`, then `scheduled_plan_version_id`, each through `PlanLimits::breachOf()`. An unfit migration is cleared and audited `migration_skipped`; an unfit scheduled change is cleared, audited `scheduled_change_dropped` and sent as `CHANGE_DROPPED`. A migration that applies still clears the scheduled change, as today
- [X] T029 [US3] `app/Services/Billing/Subscriptions.php::moveToFree()` ([R8](research.md#r8-free-that-no-longer-fits)): use `breachOf()`; on `cancellation_ended` with a breach and nothing overdue, send `FREE_NOT_FITTING` after `expire()`

**Checkpoint**: Billing green.

---

## Phase 6: User Story 4 – The super admin defines bundles (P2)

**Goal**: Bundles and one-account deals are set without a code change.

**Independent test**: Create and publish "3 hotels, 30 rooms per hotel, 5000 credits, 4,000 EGP" and see it offered; set custom terms of 5 hotels and 6,000 EGP and see the next order use them.

- [X] T030 [P] [US4] Test `tests/Feature/Billing/PlanCatalogueTest.php`: create and publish a bundle through the API; an empty limit is unlimited; `bands` and `max_rooms` answer `422`; a price on the Free plan answers `422` (Q15)
- [X] T031 [P] [US4] Test `tests/Feature/Billing/CustomTermsTest.php`: price, 5 hotels and unlimited rooms drive the next order and the limits (Q14); a field left out keeps the plan's value while an explicit `null` limit is unlimited; a limit below what the account holds is accepted; a price above 0 on a Free account answers `422`
- [X] T032 [US4] `app/Services/Billing/PlanCatalogue.php::snapshot()`: add custom `max_hotels` and `max_rooms_per_hotel`, and read all four custom fields by key presence (`array_key_exists`, not `??`). `app/Services/Billing/Subscriptions.php::setCustomTerms()`: refuse a price above 0 in state `free` ([R10](research.md#r10-custom-terms))
- [X] T033 [US4] `app/Http/Requests/Superadmin/Billing/SubscriptionChangeRequest.php`: add both limits, nullable integer ≥ 1. `app/Http/Controllers/Superadmin/AccountSubscriptionController.php::setCustomTerms()` passes the four fields

**Checkpoint**: Billing and Superadmin green.

---

## Phase 7: Polish & cross-cutting

- [X] T034 [P] Docs: `docs/subscriptions-api-documentation.md`, `docs/superadmin-billing-api-documentation.md`, `docs/payments-api-documentation.md` and `docs/ai-cost-attribution-api-documentation.md` (`hotel_added` only on old orders), `docs/notifications-api-documentation.md` (two new types), and `docs/latest-changes-2026-12-21.md` (breaking field changes for the frontend)
- [X] T035 Run the `/simplify` skill on the change
- [X] T036 `./vendor/bin/pint`, then `composer test` once. Fix failures inside the changed modules; report any other
- [X] T037 With the user's agreement, `php artisan migrate` on the development database (it converts the data, nothing is erased), then check `GET /api/plans` and one existing order. The four seeded bundles appear only on a new database; offer to create them here through the super admin screens
- [X] T038 Update the status in `specs/045-plan-bundles/spec.md` and add "As built" notes to `specs/045-plan-bundles/tasks.md`; offer `/code-review`, the commit and the frontend handoff (`/frontend-apply-changes`, after the 044 frontend work is committed)

---

## Dependencies

- Phase 2 blocks everything: T002 → T003–T005 and T008 → T006 → T007 → T009 → T010 → T011 → T012–T014 → T015 → T016 → T017.
- US1 (T019) gives `breachOf()`, which US2 and US3 use.
- US2 follows US1, because both edit `PlanLimits.php`.
- US3 needs US1 only. US4 needs Phase 2 only.
- T028, T029 and T032 share files (`Subscriptions.php`, `PlanCatalogue.php`): do them one at a time.

## Parallel examples

Parallel here means writing files side by side, never two test runs at once.

- Phase 2: T003, T004, T005 and T008 together; T012 and T013 together.
- US2: T020 and T021. US3: T025 and T026. US4: T030 and T031.

## Implementation strategy

1. **MVP**: Phases 1–4. US1 alone shows the bundles, but the room limit is only right once US2 lands, and both are P1.
2. Then US3 (change rules and notices) and US4 (super admin).
3. Polish, `/simplify`, pint, one full `composer test`. Commit only when asked.

## As built (2026-12-21)

- T032's key-presence `snapshot()` and the four custom fields were built together with T011 and T033: the same lines.
- `plan_limit_*` texts say "the plan", since the refused plan may be one the owner is choosing, and give the hotel's room count.
- **Found in review, from spec 044**: a deleted account keeps its subscription row, and its null `account` crashed `AdvanceSubscriptionsJob` for every account after it. A deleted account's trial or cancellation now ends as `expired`, and its scheduled plan applies without a limit check (`OutgrownPlanTest`).
- `/simplify`: one `waitingVersion()` serves the migration and the scheduled change; notices skip the reach lookup when they name no hotel; stale comments fixed. Left alone: locking the account row on unlimited plans (cheap, and one lock order), and skipping deleted accounts in the job (it would change renewals).
- An existing database keeps its plans, with no limits until a super admin sets them. The four seeded bundles are created only where no plan exists.
