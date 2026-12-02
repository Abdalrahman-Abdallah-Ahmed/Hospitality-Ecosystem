---

description: "Task list for plans, subscriptions and trial"
---

# Tasks: Plans, Subscriptions & Trial

**Input**: Design documents from `specs/034-plans-subscriptions-trial/`

**Prerequisites**: [plan.md](plan.md), [spec.md](spec.md), [research.md](research.md), [data-model.md](data-model.md), [contracts/subscription-api.md](contracts/subscription-api.md), [contracts/superadmin-billing-api.md](contracts/superadmin-billing-api.md), [quickstart.md](quickstart.md)

**Tests**: Included. `CLAUDE.md` and the constitution require them; [quickstart.md](quickstart.md) names what each must prove.

**Organization**: By user story, in priority order. The catalogue and subscription models are foundational because every story reads them; the super-admin catalogue *endpoints* belong to US7.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: Can run in parallel (different files, no dependency on an unfinished task)
- **[Story]**: The user story in [spec.md](spec.md) this task belongs to

## Rules for every task

- Billing tables are account-level: no `BelongsToHotel`. Every tenant read goes through the caller's account (`$user->account()`); another account's id is `404`.
- Only `Subscriptions`, `PlanChanges` and `SubscriptionPayments` write `subscriptions`. State columns are not in `$fillable`. Every transition runs in `DB::transaction()` with `lockForUpdate()` on the subscription row and writes one event (`EventLogger::recordPlatform('platform.billing.<verb>', …)` for super-admin and system actions, `EventLogger::record()` on the account for owner actions).
- Amounts are integer minor units (`*_minor`, `bigint`). Proration and VAT use `Brick\Math\BigRational`/`BigDecimal` with `RoundingMode::HALF_UP`, once per line, then summed ([R5](research.md#r5-money)). Never floats.
- Orders and their lines are immutable after insert, except `paid_at` and `payment_reference`, written only by `SubscriptionPayments::confirmPaid()`.
- Catalogue rows with `published_at` set are immutable (model refuses `update`).
- Controllers stay thin and return `apiResponse()` with Resources. Hotel-facing resources never include credit rates, provider cost or exchange rates.
- Feature tests in `tests/Feature/Billing/` (new folder): `uses(RefreshDatabase::class)`, API key in `beforeEach` (`putenv('API_KEY=test-api-key')` + `config(['app.api_key' => 'test-api-key'])`), records built with `Model::create([...])`, time moved with `$this->travelTo()`. Write each story's tests first and see them fail.
- Run one test run at a time: `php artisan test tests/Feature/Billing --parallel --processes=4`, and `composer test` where a task says so. Zero tests reported is a failure.
- Run `./vendor/bin/pint` before proposing a commit. Commit only when asked.

---

## Phase 1: Setup

**Purpose**: Branch, baseline, config

- [X] T001 Create and switch to branch `034-plans-subscriptions-trial` from `main`, carrying the uncommitted spec, plan, master-plan and constitution changes; leave the untracked `storage/framework/lsp-*.php` file out of any commit
- [X] T002 Check `docker ps -a`: use `hospitality-postgres` if running; otherwise `docker compose -f .postgres/compose.yaml up -d`, never while `pilot-postgres` is in use and never touching the shared volume. Run `composer test` to record a passing baseline; report existing failures rather than fixing them
- [X] T003 [P] Create `config/billing.php` with `trial_days` (14), `trial_credit_allowance` (200), `trial_hotel_limit` (1), `trial_reminder_days` ([3, 1]), `vat_rate` ('0.1400', a string), `upgrade_credit_validity_months` (12), each read through `env()` with those defaults, per [data-model.md](data-model.md#config-configbillingphp)
- [X] T004 [P] Create `lang/en/billing.php` with the messages: `subscription_inactive` ("Your subscription has ended. Choose a plan to continue."), `custom_terms` ("Your account has a custom agreement. Contact us to change it."), `trial_hotel_limit` ("This trial account has reached its hotel limit. Choose a plan or raise the limit."), plus the `422` messages listed in [contracts/subscription-api.md](contracts/subscription-api.md)

---

## Phase 2: Foundational

**Purpose**: Tables, models, enums, the money helper and the trial hook every story uses. **No story can start until this phase is done.**

### Enums

- [X] T005 [P] Create `app/Enums/SubscriptionState.php` (`trial`, `active`, `grace`, `billing_suspended`, `cancelled`, `expired`) with `readOnly(): array` returning `[self::EXPIRED]` and `aiAllowed(): bool` returning `! in_array($this, self::readOnly())`, documenting that `grace` and `billing_suspended` are entered only by SPEC-112
- [X] T006 [P] Create `app/Enums/PlanStatus.php` (`draft`, `published`, `retired`), `app/Enums/OrderKind.php` (`first_period`, `period`, `upgrade`, `hotel_added`, `adjustment`) and `app/Enums/BillingInterval.php` (`month`)
- [X] T007 [P] Add `ROOMS = 'rooms'` to `app/Enums/MeterFeature.php` in the Scale group: `unit()` 'rooms', `category()` 'seat', `label()` 'Rooms'; leave every existing code unchanged

### Migrations (dated `2026_12_01`, never edit a shipped one)

- [X] T008 Create `database/migrations/2026_12_01_000001_create_credit_rate_sets_table.php`: `id` uuid, `version` int **unique**, `rates` jsonb, `published_at` timestampTz nullable, timestamps, no soft delete
- [X] T009 Create `database/migrations/2026_12_01_000002_create_plans_and_plan_versions_tables.php`: `plans` (`id`, `code` string unique, `name`, `description` text nullable, `status` string default 'draft', `current_version_id` uuid nullable, timestamps, softDeletes) and `plan_versions` (`id`, `plan_id` fk restrictOnDelete, `version` int, **unique `(plan_id, version)`**, `currency` char(3), `billing_interval` string default 'month', `included_credits` integer, `credit_rate_set_id` fk restrictOnDelete, `bands` jsonb, `published_at` timestampTz nullable, timestamps); then add the `plans.current_version_id` foreign key to `plan_versions` (nullOnDelete)
- [X] T010 [P] Create `database/migrations/2026_12_01_000003_create_topup_packs_table.php`: `id`, `name`, `credits` integer, `price_minor` bigint, `currency` char(3), `validity_months` integer default 12, `status` string default 'draft', timestamps
- [X] T011 [P] Create `database/migrations/2026_12_01_000004_create_exchange_rates_table.php`: `id`, `currency` char(3), `usd_per_unit` decimal(18,8), `effective_from` date, **unique `(currency, effective_from)`**, `created_by` uuid fk `users` nullOnDelete, timestamps
- [X] T012 Create `database/migrations/2026_12_01_000005_create_subscriptions_table.php` with every column in [data-model.md § subscriptions](data-model.md#subscriptions-1): `hotel_group_id` fk restrictOnDelete **unique**, `state` string, `plan_version_id` nullable fk, `terms` jsonb nullable, `has_custom_terms` boolean default false, `trial_ends_at` timestampTz nullable, `trial_credit_allowance` integer default 0, `trial_hotel_limit` integer default 1, `trial_reminders_sent` jsonb default '[]', `period_anchor_at` timestampTz nullable, `current_period_id` uuid nullable (fk added in T013), `pending_plan_version_id`, `pending_terms` jsonb, `pending_order_id` uuid nullable (fk added in T014), `scheduled_plan_version_id`, `migrate_to_plan_version_id`, `cancel_at_period_end` boolean default false, `cancelled_at`, `expired_at`, timestamps; indexes on `state`, `plan_version_id`, and a partial index on `trial_ends_at` where `state = 'trial'`
- [X] T013 Create `database/migrations/2026_12_01_000006_create_subscription_periods_table.php`: `id`, `subscription_id` fk cascadeOnDelete, `starts_at`, `ends_at` timestampTz, **unique `(subscription_id, starts_at)`**, `plan_version_id` fk, `terms` jsonb, `included_credits` integer, `order_id` uuid nullable, timestamps; add the `subscriptions.current_period_id` fk (nullOnDelete)
- [X] T014 Create `database/migrations/2026_12_01_000007_create_orders_tables.php`: `orders` with every column in [data-model.md § orders](data-model.md#orders) (`hotel_group_id` fk **restrictOnDelete**, `subscription_id`, `subscription_period_id` nullable, `kind`, `service_from`, `service_to`, `currency` char(3), `net_minor`, `vat_rate` decimal(5,4), `vat_minor`, `total_minor` bigint, `idempotency_key` string **unique**, `voids_order_id` nullable self-fk, `reason` text nullable, `paid_at`, `payment_reference`, `created_by` nullable fk users), index `(hotel_group_id, created_at)`; and `order_lines` (`order_id` fk cascadeOnDelete, `hotel_id` nullable fk nullOnDelete, `hotel_name`, `room_count` integer, `band_min_rooms` integer, `band_max_rooms` integer nullable, `fee_minor`, `proration_numerator`, `proration_denominator`, `net_minor` bigint, timestamps); add the fks `subscriptions.pending_order_id` and `subscription_periods.order_id` (nullOnDelete)
- [X] T015 Create `database/migrations/2026_12_01_000008_drop_contract_value_from_hotel_groups.php` dropping `hotel_groups.contract_value_monthly` (`down()` re-adds it as decimal(10,2) nullable), per [R12](research.md#r12-margin-without-the-hand-filled-value)

### Models

- [X] T016 [P] Create `app/Models/CreditRateSet.php` (UUID, `$fillable` `version`, `rates`; cast `rates` array, `published_at` datetime; `updating` hook throws `DomainRuleException` when `published_at` was already set; `rateFor(string $code): int`). Validate in a static `assertValidRates(array)`: every key a `MeterFeature` with `category() === 'cost_driver'` or `whatsapp_outbound`, every value an integer ≥ 0
- [X] T017 [P] Create `app/Models/Plan.php` and `app/Models/PlanVersion.php`: UUID, SoftDeletes on `Plan` only, casts (`status` → `PlanStatus`, `bands` → array, `published_at` → datetime), relations (`Plan::versions()`, `currentVersion()`, `PlanVersion::plan()`, `creditRateSet()`), immutability once published like T016, `PlanVersion::bandFor(int $rooms): array`, and static `PlanVersion::assertValidBands(array $bands)` enforcing: sorted, first `min_rooms` = 0, each `min_rooms` = previous `max_rooms` + 1, only the last has `max_rooms = null`, every `fee_minor` integer ≥ 0 (FR-002). `Plan` uses `Filterable` with `$searchable = ['code', 'name']`
- [X] T018 [P] Create `app/Models/TopupPack.php` and `app/Models/ExchangeRate.php` (casts, `ExchangeRate::forDate(string $currency, CarbonInterface $date): ?self` = latest `effective_from` ≤ date; ExchangeRate has no update path: `updating` throws)
- [X] T019 Create `app/Models/Subscription.php`: UUID, `$fillable` limited to nothing state-bearing (empty array; services use `forceFill`), casts (`state` → `SubscriptionState`, `terms`/`pending_terms`/`trial_reminders_sent` → array, timestamps → datetime, booleans), relations (`account()` → `HotelGroup` via `hotel_group_id`, `planVersion()`, `currentPeriod()`, `periods()`, `orders()`, `pendingPlanVersion()`, `scheduledPlanVersion()`), helpers `isReadOnly()`, `aiAllowed()`, `daysRemainingInTrial()`; `Filterable`
- [X] T020 [P] Create `app/Models/SubscriptionPeriod.php` (immutable after insert: `updating` throws), `app/Models/Order.php` (casts `kind` → `OrderKind`; `updating` throws unless the only dirty columns are `paid_at`, `payment_reference`, `updated_at`; `lines()`, `voids()`, `scopeNotVoided()` excluding amounts that an adjustment voids; `Filterable`) and `app/Models/OrderLine.php` (immutable)
- [X] T021 Update `app/Models/HotelGroup.php`: remove `contract_value_monthly` from `$fillable` and `$casts`; add `subscription(): HasOne`; add a `created` hook calling `app(Subscriptions::class)->startTrial($account)` (R1) with a comment that seeders running `WithoutModelEvents` call it themselves
- [X] T022 Update `app/Models/Room.php` `booted()`: `created`, `deleted`, `restored`, and `updated` when `hotel_id` changed → recount the account's seats through `MeteringService::safely()`, mirroring `Hotel::recountSeats()`; and add `MeterFeature::ROOMS` to `MeteringService::recountSeats()` in `app/Services/Metering/MeteringService.php` counting `Room::withoutGlobalScope('hotel')->whereIn('hotel_id', $hotelIds)` (non-deleted rooms, any status), per [R11](research.md#r11-room-count-as-a-seat)

### Shared services and helpers

- [X] T023 Create `app/Support/Billing/Money.php`: `prorate(int $feeMinor, int $num, int $den): int` and `vat(int $netMinor, string $rate): int`, both `BigRational` with `RoundingMode::HALF_UP`; plus `BillingPeriods::endOf(CarbonInterface $anchor, int $index)` in `app/Support/Billing/BillingPeriods.php` computing `anchor->copy()->addMonthsNoOverflow($index + 1)` from the anchor, never from the previous end ([R6](research.md#r6-billing-periods))
- [X] T024 Create `app/Services/Billing/Orders.php`: `forPeriod(Subscription, SubscriptionPeriod)`, `forFirstPeriod(Subscription, array $terms, CarbonInterface $at)`, `forUpgrade(Subscription, array $oldTerms, array $newTerms, CarbonInterface $at)`, `forHotelAdded(Subscription, Hotel, CarbonInterface $at)`, `void(Order, string $reason, ?User $by)` and `adjust(HotelGroup, int $netMinor, string $reason, User $by)`. Each reads the account's hotels and `Room::withoutGlobalScope('hotel')` counts at that moment, writes one line per hotel (name, room count, band, fee, proration fraction, net), applies VAT from `config('billing.vat_rate')` storing the rate, and uses the idempotency keys in [data-model.md](data-model.md#orders) so a repeat returns the existing row
- [X] T025 Create `app/Services/Billing/Subscriptions.php` with `startTrial(HotelGroup)`: idempotent (returns the existing subscription), state `trial`, `trial_ends_at` = now + `billing.trial_days`, allowance and hotel limit from config, dispatches `TrialStarted`, records `billing.trial_started`. Create `app/Events/Billing/{TrialStarted,SubscriptionActivated,SubscriptionPeriodStarted,SubscriptionUpgraded,SubscriptionExpired}.php` with the payloads in [data-model.md](data-model.md#events-dispatched-consumed-by-spec-111)
- [X] T026 Update `database/seeders/DatabaseSeeder.php` (and any seeder creating accounts under `WithoutModelEvents`) to call `Subscriptions::startTrial()` for each seeded account, and seed one published `CreditRateSet` (rates from the credit-rate estimate: guest reply/proactive/memory/knowledge page 1, recommendation 2, advisor 3, insights 4, `whatsapp_outbound` 0) and two published EGP plans for development only
- [X] T027 Create `tests/Feature/Billing/BillingFoundationTest.php`: band validation (gap, overlap, open end, negative fee all refused), published catalogue rows refuse updates, `Money::prorate`/`vat` rounding cases, `BillingPeriods::endOf` for anchors 31 Jan and 30 Jan (→ 28 Feb, 31 Mar), order immutability, the `subscriptions.hotel_group_id` unique index, and `MeterFeature::ROOMS` recount after room create/delete
- [X] T028 Run `php artisan migrate` on the dev database and `composer test`; the existing suite must pass with every test account now on a trial; compare the run time with the 300-second target and report the difference (each account now also writes a subscription and an audit row)

**Checkpoint**: Schema and models exist, every new account gets a trial, existing behaviour is unchanged.

---

## Phase 3: User Story 1 - A new account starts on a trial (Priority: P1) 🎯 MVP

**Goal**: Registration and super-admin creation start a 14-day trial; a trial account holds one hotel unless raised.

**Independent Test**: Register, then `GET /api/subscription` shows `trial`, ends in 14 days, with the allowance.

- [X] T029 [P] [US1] Write `tests/Feature/Billing/SubscriptionTrialTest.php`: US1-1 (register → trial, `ends_at` = +14 days, allowance), US1-2 (owner and another admin see trial and days remaining), US1-3 (a write works during the trial), US1-4 (super-admin `POST /api/superadmin/accounts` → trial), `TrialStarted` dispatched once
- [X] T030 [P] [US1] Write `tests/Feature/Billing/TrialHotelLimitTest.php`: US1-5/6 through `POST /api/superadmin/accounts/{account}/hotels` (2nd hotel → `422`, `body.reason = "trial_hotel_limit"`, no hotel created; after `PUT …/subscription/trial-hotel-limit` with 3, 2nd and 3rd created, 4th refused; the limit no longer applies once `active`; an account already over the limit keeps its hotels), per [R10](research.md#r10-the-trial-hotel-limit)
- [X] T031 [US1] Create `app/Policies/SubscriptionPolicy.php` (`view`: the subscription's account is `$user->account()` and the user is its owner, or an admin whose `accessibleHotelIds()` contains every hotel id of the account; `change`: `isOwner()` of that account) and register it; per [R13](research.md#r13-who-may-do-what)
- [X] T032 [US1] Create `app/Http/Resources/Billing/SubscriptionResource.php` with exactly the shape in [contracts/subscription-api.md § GET /subscription](contracts/subscription-api.md#get-subscription--200), including `can_change_plan` (owner and not `has_custom_terms`); no credit rates, cost or exchange rates
- [X] T033 [US1] Create `app/Http/Controllers/Billing/SubscriptionController.php` with `show` (authorize `view`, return the caller's account subscription) and register `GET /subscription` in `routes/api.php` inside the tenant group
- [X] T034 [US1] Create `app/Services/Billing/TrialLimits.php` with `assertCanAddHotel(HotelGroup)` (throws `DomainRuleException` 422 with reason `trial_hotel_limit` when state is `trial` and the account's hotel count ≥ `trial_hotel_limit`) and call it at the start of `HotelAdministration::create()` in `app/Services/Superadmin/HotelAdministration.php`; make the exception render `body.reason`
- [X] T035 [US1] Add `PUT /accounts/{account}/subscription/trial-hotel-limit` (`{ limit ≥ 1, reason }`) to `routes/superadmin.php` through a new `app/Http/Controllers/Superadmin/AccountSubscriptionController.php` method `updateTrialHotelLimit` and request `app/Http/Requests/Superadmin/Billing/TrialHotelLimitRequest.php`, recording `platform.billing.trial_hotel_limit_changed` with the reason
- [X] T036 [US1] Add the new routes to `tests/Inventory/entry_points.php` with their covering tests, run `php artisan test tests/Feature/Billing tests/Feature/Superadmin` and fix within the module

**Checkpoint**: Every account is on a trial and the owner can see it.

---

## Phase 4: User Story 2 - The owner picks a plan (Priority: P1)

**Goal**: Owner chooses a plan → pending choice + first order; paying activates it.

**Independent Test**: Two hotels (12, 45 rooms) → choose → `201`, amount = band 1 + band 2 + VAT, still `trial`; super admin marks paid → `active`, period from that moment.

- [X] T037 [P] [US2] Write `tests/Feature/Billing/PlanChoiceTest.php`: US2-1 (pending choice, snapshot of version/bands/rates, `first_period` amount, state still `trial`), US2-1a (mark paid → `active`, `period_anchor_at` = paid moment, period +1 month, `SubscriptionActivated` and `SubscriptionPeriodStarted` with `included_credits`), US2-1b (second choice voids the first amount through an `adjustment`), US2-1c (trial ends with an unpaid choice → `expired`, choice still payable, paying activates), US2-1d (super admin `activate_without_payment` → `active` at once, event names the super admin), US2-2 (lines per hotel, total = sum + 14 % VAT exactly), US2-3 (period allowance = plan credits); refusals in [contracts § POST /subscription/plan](contracts/subscription-api.md#post-subscriptionplan) (retired plan, other currency, same version → `422`); mark-paid twice with the same reference → `200`, one activation, one event; a different reference → `409`; a voided amount → `409`
- [X] T038 [P] [US2] Write `tests/Feature/Billing/SubscriptionAuthorizationTest.php`: US2-4 (non-owner admin: change `403`, view `200`), US2-5 (employee `403` on every route in the contract, with and without a staff role granting everything), US7-6 (impersonation session → change refused), account A's admin gets `404` for account B's order; an admin of a two-hotel account who reaches only one hotel gets `403` on `GET /subscription` and the order routes (C1); `GET /subscription`, `/plans` and `/orders` responses contain no `credit_rates`, cost or exchange-rate keys (FR-029a)
- [X] T039 [US2] Create `app/Services/Billing/PlanCatalogue.php` with `publishedPlans()` and `snapshot(PlanVersion, ?array $custom = null): array` building `terms` (`plan_code`, `plan_version`, `currency`, `bands`, `included_credits`, `credit_rate_set_id`, `credit_rate_set_version`, `credit_rates`, `custom`)
- [X] T040 [US2] Add to `app/Services/Billing/Subscriptions.php`: `choose(Subscription, PlanVersion, User $by)` for `trial`/`expired` (voids an earlier unpaid pending amount, writes `pending_*`, creates the `first_period` amount through `Orders::forFirstPeriod`), and `activate(Subscription, CarbonInterface $at, ?User $by, bool $withoutPayment = false)` (anchor, first period row with `included_credits`, terms from pending, clears pending, ends trial, events), all locked and audited
- [X] T041 [US2] Create `app/Services/Billing/SubscriptionPayments.php` with `confirmPaid(Order, string $reference, ?User $by)`: idempotent — the same amount with the same reference returns the existing result with no write; refuses (409) a different reference on a paid amount and any voided amount; sets `paid_at`/`payment_reference`; for a `first_period` amount that is the subscription's `pending_order_id`, calls `Subscriptions::activate()` in the same transaction; documented as the method SPEC-112's gateway calls ([R4](research.md#r4-when-a-plan-becomes-active))
- [X] T042 [US2] Add `plans` (`GET /plans`, published current versions) and `choose` (`POST /subscription/plan`, `201` from trial/expired) to `SubscriptionController`, with `app/Http/Requests/Billing/ChoosePlanRequest.php` (`plan_id` required uuid exists in `plans`) and `app/Http/Resources/Billing/PlanResource.php` (bands, fees, included credits, currency; no credit rates); routes in `routes/api.php` with `not_impersonating` on `POST`
- [X] T043 [US2] Create `app/Http/Controllers/Billing/OrderController.php` (`index` with `GenericIndexRequest` + `GenericQuery::apply()`, newest first; `show` scoped to the caller's account, `404` otherwise) and `app/Http/Resources/Billing/OrderResource.php` matching [contracts § orders](contracts/subscription-api.md#get-subscriptionordersid--200); routes `GET /subscription/orders` and `/{order}`
- [X] T044 [US2] Add super-admin routes in `routes/superadmin.php`: `POST /orders/{order}/mark-paid` (`{ reference }` → `confirmPaid`), `POST /accounts/{account}/subscription/plan` (`{ plan_version_id, apply, activate_without_payment? }`), `GET /accounts/{account}/subscription`, `GET /accounts/{account}/orders`, through `AccountSubscriptionController` and a new `app/Http/Controllers/Superadmin/OrderController.php`, with requests in `app/Http/Requests/Superadmin/Billing/` and resources in `app/Http/Resources/Superadmin/Billing/` (full terms incl. credit rates)
- [X] T045 [US2] Add the routes to `tests/Inventory/entry_points.php`, add a subscription and an order to `tests/Feature/Invariants/TenantIsolationTest.php`'s dataset, run `php artisan test tests/Feature/Billing tests/Feature/Superadmin`

**Checkpoint**: The sale works end to end with a manual payment.

---

## Phase 5: User Story 3 - An unconverted trial becomes read-only (Priority: P1)

**Goal**: Expired → writes refused with `402`, no AI, guest gets the unavailable reply; paying restores.

**Independent Test**: Trial end in the past + job run → `POST /api/reservation` `402`, `GET` `200`, guest message gets `UNAVAILABLE_REPLY` with no provider call.

- [X] T046 [P] [US3] Write `tests/Feature/Billing/ReadOnlyAccountTest.php`: US3-1 (job expires the trial), US3-2 (`POST`, `PUT`, `DELETE` on hotel routes → `402`, `body.reason = "subscription_inactive"`, `body.state = "expired"`, distinguishable from `403`), US3-3 (lists, show, export, `GET /user`, logout, voucher generation work), US3-4 (owner chooses, pays → writes work), a bound record id of another hotel is still `404` not `402` ordering checked against `not_suspended`; and US3-5 (inbound WhatsApp from a guest of an expired hotel: agent faked and asserted never called, reply is `ProcessInboundWhatsAppMessageJob::UNAVAILABLE_REPLY`, inbound stored, `AiRun` refused with reason `subscription_inactive`); and the admin advisor returns its existing unavailable response
- [X] T047 [P] [US3] Write `tests/Feature/Invariants/SubscriptionRouteInventoryTest.php`: every non-GET route in the tenant group carries `subscription_active` except an explicit list (`POST api/logout`, `POST api/subscription/plan`, `POST api/reservation/{reservation}/voucher`), failing by route name for anything else, modelled on `SuspensionRouteInventoryTest`
- [X] T048 [US3] Create `app/Support/Billing/SubscriptionRefusal.php` (`inactive(SubscriptionState)` → `apiResponse(__('billing.subscription_inactive'), 402, ['reason' => 'subscription_inactive', 'state' => …])`, `customTerms()` → `409`)
- [X] T049 [US3] Create `app/Http/Middleware/EnsureSubscriptionActive.php`: passes `GET`/`HEAD`; passes when `TenantContext::hotelIds() === null`; otherwise resolves the account of `TenantContext::currentHotelId()` (or the user's account), memoised for the request, and returns `SubscriptionRefusal::inactive()` when the state is read-only ([R2](research.md#r2-read-only-for-an-expired-account))
- [X] T050 [US3] Register alias `subscription_active` in `bootstrap/app.php`, add it to `prependToPriorityList(SubstituteBindings::class, …)` after `EnsureNotSuspended`, add it to the tenant group in `routes/api.php` after `not_suspended`, and opt out with `->withoutMiddleware('subscription_active')` on logout, `POST /subscription/plan` and the voucher generation route
- [X] T051 [US3] Create `app/Exceptions/AiRefusedException.php` (abstract, extends `RuntimeException`, `reason(): string`), make `app/Exceptions/AiSpendCeilingExceededException.php` extend it (`reason()` 'spend_ceiling'), and create `app/Exceptions/SubscriptionInactiveException.php` (`reason()` 'subscription_inactive') ([R3](research.md#r3-no-ai-for-an-expired-account))
- [X] T052 [US3] In `app/Support/Ai/AiCostContext.php` `for()`, outermost context only, before and outside the existing ceiling `try` block (so `AiRun::refused` is recorded once): throw `SubscriptionInactiveException` when `$account?->subscription` is not `aiAllowed()`, calling `AiRun::refused(…, 'subscription_inactive')` first; and change the `catch (AiSpendCeilingExceededException …)` in `AiCostContext`, `app/Http/Controllers/AiPlatform/AiAdvisorController.php`, `app/Jobs/ExtractGuestMemoriesJob.php` (both places), `app/Jobs/IndexKnowledgeDocumentJob.php` (both places) and `app/Jobs/ProcessInboundWhatsAppMessageJob.php` to catch `AiRefusedException`, keeping each site's existing handling and logging `$e->reason()` where it logs today; and make `app/Jobs/CreateAiInsightsJob.php`, `app/Jobs/GenerateActivityRecommendationsJob.php` and `app/Jobs/SyncKnowledgeChunksJob.php` catch `AiRefusedException`, log one line with `$e->reason()` and end without retry (today they catch nothing), per the table in [R3](research.md#r3-no-ai-for-an-expired-account); test each in `ReadOnlyAccountTest`
- [X] T053 [US3] In `app/Jobs/EvaluateProactiveTriggersJob.php`, skip every hotel whose account subscription is read-only (proactive messages use no AI, so `AiCostContext` does not stop them), and test in `tests/Feature/Billing/ReadOnlyAccountTest.php` that an expired account's due proactive trigger sends nothing and creates no message (FR-015)
- [X] T054 [US3] Create `app/Jobs/Billing/AdvanceSubscriptionsJob.php` (`onQueue(QueueLane::DEFAULT->value)` in the constructor, `$timeout` 300) with the expiry part now: for each `trial` past `trial_ends_at` and each `cancelled` past its period end, lock, set `expired`, `expired_at`, dispatch `SubscriptionExpired`, record `billing.expired` as system; schedule it in `routes/console.php` `->everyFifteenMinutes()->withoutOverlapping()`; list it in `tests/Inventory/entry_points.php` as `'scope' => 'cross_hotel'` with reason "Account-level subscription lifecycle"
- [X] T055 [US3] Add trial reminders to the job and create `app/Notifications/TrialEndingNotification.php` (queued mail to the account owner, English): at 3 days, 1 day and on expiry, each recorded in `trial_reminders_sent` so it goes once; test in `tests/Feature/Billing/SubscriptionLifecycleJobTest.php` (US3-6, repeated runs send once, `Notification::fake()`)
- [X] T056 [US3] Run `php artisan test tests/Feature/Billing tests/Feature/Concierge tests/Feature/AiPlatform`, then `composer test` (the middleware and AI change touch every module)

**Checkpoint**: The trial has an end, and nothing but paying gets past it.

---

## Phase 6: User Story 4 - The owner upgrades or downgrades (Priority: P2)

**Goal**: Upgrade now with a prorated charge and the full credit difference; downgrade at renewal.

**Independent Test**: Halfway through, fee 100 → 200 per hotel, credits 1000 → 3000: `upgrade` amount of 50 per hotel + VAT, `SubscriptionUpgraded` with 2000 credits valid 12 months.

- [X] T057 [P] [US4] Write `tests/Feature/Billing/PlanChangeTest.php`: US4-1 (upgrade amount per hotel = `(new − old) × remaining/period`, terms switched, event with full difference and expiry = at + `billing.upgrade_credit_validity_months`), US4-2 (`202`, nothing changes), US4-3 (`DELETE /subscription/scheduled-change`), US4-4 (renewal applies the smaller plan's *current* version), US4-5 (period end unchanged), equal fee → scheduled, two upgrades in one period each prorated from their own moment, a newer scheduled change replaces the older, `cancelled` → `422`
- [X] T058 [US4] Create `app/Services/Billing/PlanChanges.php` with `compare(Subscription, PlanVersion): int` (account total fee for the current period under each, from current hotels and room counts, [R8](research.md#r8-upgrade-or-downgrade)), `upgrade(...)` (locked: `Orders::forUpgrade`, swap `plan_version_id` and `terms`, dispatch `SubscriptionUpgraded`, audit) and `schedule(...)` / `cancelScheduled(...)`
- [X] T059 [US4] Route `POST /subscription/plan` for an `active` subscription through `PlanChanges` in `SubscriptionController::choose` (`200` with `order` on upgrade, `202` on schedule) and add `DELETE /subscription/scheduled-change` with `not_impersonating`
- [X] T060 [US4] Run `php artisan test tests/Feature/Billing`

---

## Phase 7: User Story 5 - Renewal and the order each period (Priority: P2)

**Goal**: Periods renew automatically with the right amount; hotels added mid-period are prorated.

**Independent Test**: Advance past period end: new period from the old end; band follows the new room count; two runs → one period.

- [X] T061 [P] [US5] Extend `tests/Feature/Billing/SubscriptionLifecycleJobTest.php` with US5-1…6 (renewal from old end, room count 28 → 33 billed at band 2 next period only, hotel added mid-period → prorated `hotel_added`, hotel removed → no refund, double run → one period and one amount, the amount lines show hotel, rooms, band, fee, proration, net, VAT, total) and create `tests/Feature/Billing/BillingPeriodTest.php` (anchor 31 Jan → 28 Feb → 31 Mar; missed runs create each missed period once, in order)
- [X] T062 [US5] Add renewal to `AdvanceSubscriptionsJob` and `Subscriptions::renew(Subscription, CarbonInterface $now)`: for each `active` subscription whose current period has ended, loop until the current period contains now: apply `migrate_to_plan_version_id` or `scheduled_plan_version_id` (snapshot of that version) first, create the next `subscription_periods` row (`starts_at` = previous `ends_at`, `ends_at` = `BillingPeriods::endOf(anchor, n)`), its `period` amount, dispatch `SubscriptionPeriodStarted`, audit as system; a unique-violation on the period means already done
- [X] T063 [US5] Charge a hotel added to an `active` account: call `Orders::forHotelAdded()` from `HotelAdministration::create()` after the hotel is created (and from a `Hotel` `updated` hook when `hotel_group_id` changes into an active account), prorated for the rest of the current period ([R10](research.md#r10-the-trial-hotel-limit))
- [X] T064 [US5] Run `php artisan test tests/Feature/Billing tests/Feature/Superadmin`

---

## Phase 8: User Story 7 - Super admin manages the catalogue and custom deals (Priority: P2)

**Goal**: Versioned catalogue; custom terms per account; trial extension; migration of subscribers.

**Independent Test**: Edit a published plan → new version; an existing subscriber renews on the old terms; custom fee changes only that account.

- [X] T065 [P] [US7] Write `tests/Feature/Billing/PlanCatalogueTest.php`: US7-1 (editing a published plan creates version n+1; existing subscriber's renewal uses its snapshot), US7-2 (migrate → applied at each subscriber's next renewal, count returned, audited), US7-3 (retired plan not in `GET /api/plans`, subscribers keep it), draft edits in place, credit-rate set must be published to be referenced, band rules refused with `422`; all writes audited with the super admin as actor
- [X] T066 [P] [US7] Write `tests/Feature/Billing/CustomTermsTest.php`: US7-4 (custom fee/credits change only that account's next amounts; `has_custom_terms` shown to super admin), US7-4a / FR-018a (owner `POST /subscription/plan` and scheduled change → `409 custom_terms`; cancel, resume and view still work), removing custom terms returns to the plan version at next renewal, US7-5 (extend trial: only in `trial`, later than now and the current end, audited)
- [X] T067 [US7] Add to `app/Services/Billing/PlanCatalogue.php`: `createPlan`, `createVersion` (copy of current with changes, draft), `updateDraftVersion`, `publishVersion` (sets `published_at`, `plans.current_version_id`, `status` published), `retire`, `migrateSubscribers(PlanVersion $from, PlanVersion $to)` (sets `migrate_to_plan_version_id`), `createRateSet`/`publishRateSet`, top-up pack and exchange-rate writes; each audited
- [X] T068 [US7] Create `app/Http/Controllers/Superadmin/{PlanController,PlanVersionController,CreditRateSetController,TopupPackController,ExchangeRateController}.php` with requests in `app/Http/Requests/Superadmin/Billing/` (band validation through `PlanVersion::assertValidBands`, rates through `CreditRateSet::assertValidRates`, `currency` size 3 uppercase, `usd_per_unit` > 0) and resources in `app/Http/Resources/Superadmin/Billing/`; register every route in [contracts/superadmin-billing-api.md § Catalogue](contracts/superadmin-billing-api.md#catalogue) in `routes/superadmin.php`
- [X] T069 [US7] Add custom terms and trial extension: `Subscriptions::setCustomTerms(...)`, `clearCustomTerms(...)`, `extendTrial(...)`, routes `PUT`/`DELETE /accounts/{account}/subscription/custom-terms` and `POST …/extend-trial`; make `SubscriptionController::choose` and the scheduled-change route return `SubscriptionRefusal::customTerms()` when `has_custom_terms` (FR-018a)
- [X] T070 [US7] Add `POST /accounts/{account}/orders/adjustments` (void or correction with reason, FR-024) to `Superadmin\OrderController`
- [X] T071 [US7] Extend `GET /api/superadmin/accounts`: `filter[subscription_state]` and `filter[plan_id]` in `app/Http/Requests/Superadmin/AccountIndexRequest.php`, a `subscription` summary in `app/Http/Resources/Superadmin/AccountResource.php` (eager-loaded, no N+1), and remove `contract_value_monthly` from the account store/update requests and resource; update `tests/Feature/Superadmin/AccountAdministrationTest.php` (FR-031)
- [X] T072 [US7] Run `php artisan test tests/Feature/Billing tests/Feature/Superadmin`

---

## Phase 9: User Story 6 - Cancelling (Priority: P3)

**Goal**: Cancel to period end, resume before it, expire after.

**Independent Test**: Cancel → `cancelled` with service; travel past end + job → `expired`; resubscribe → `active`.

- [X] T073 [P] [US6] Write `tests/Feature/Billing/CancellationTest.php`: US6-1 (cancel from `active`, scheduled change cleared, no renewal), US6-2 (resume before end → `active`, renews), US6-3 (job after end → `expired`), cancel allowed with custom terms, cancel outside `active` → `422`, resume after end → `422`
- [X] T074 [US6] Add `Subscriptions::cancel()` and `resume()` and the routes `POST /subscription/cancel` and `POST /subscription/resume` (`not_impersonating`) in `SubscriptionController`; renewal in `AdvanceSubscriptionsJob` skips `cancelled`
- [X] T075 [US6] Run `php artisan test tests/Feature/Billing`

---

## Phase 10: User Story 8 - Margin uses real subscription revenue (Priority: P3)

**Goal**: Margin reads subscription revenue in EGP converted to USD; no hand-filled value.

**Independent Test**: 3000 EGP net in range with a rate → revenue and margin shown; no rate → null "no exchange rate"; trial → null.

- [X] T076 [P] [US8] Update `tests/Feature/AiPlatform/AiCostAttributionTest.php` and the `FlagAiCostOverrunsJob` tests: US8-1 (revenue net of VAT, apportioned by time over the requested range, rate and converted figure shown), US8-2 (trial/expired with no amount → null with reason), US8-3 (contract value gone from requests and responses), no rate → null `no exchange rate`, non-calendar-month range now returns a margin
- [X] T077 [US8] Create `app/Services/Billing/SubscriptionRevenue.php`: `forRange(HotelGroup, CarbonInterface $from, CarbonInterface $to)` returns `{ amount_minor, currency, usd, rate, reason }` from non-voided `period`/`first_period`/`upgrade`/`hotel_added` amounts' `net_minor` × overlap fraction of `[service_from, service_to]`, converted with `ExchangeRate::forDate(currency, service_from)` ([R12](research.md#r12-margin-without-the-hand-filled-value)); revenue only, nothing under `app/Services/Reports/` (keeps `CostVisibilityTest` green)
- [X] T078 [US8] Rewrite `margin()` in `app/Http/Controllers/Superadmin/AiCostController.php` to the shape in [contracts § AI cost](contracts/superadmin-billing-api.md#ai-cost-get-ai-cost), dropping `isWholeCalendarMonth`; update `app/Jobs/AiCost/FlagAiCostOverrunsJob.php` to compare month-to-date cost with `SubscriptionRevenue::forRange()` USD, skipping accounts with a null revenue, and update its `basis` text
- [X] T079 [US8] Run `php artisan test tests/Feature/AiPlatform tests/Feature/Superadmin`

---

## Phase 11: Polish & Cross-Cutting

- [X] T080 [P] Create `docs/subscriptions-api-documentation.md` (tenant routes, refusals `402`/`409`, examples from [contracts/subscription-api.md](contracts/subscription-api.md))
- [X] T081 [P] Create `docs/superadmin-billing-api-documentation.md` (catalogue, account subscription, mark paid, adjustments, exchange rates)
- [X] T082 [P] Update `docs/ai-cost-attribution-api-documentation.md` (margin shape), `docs/superadmin-accounts-api-documentation.md` (filters, subscription summary, contract value removed), `docs/auth-api-documentation.md` (registration starts a trial; writes may answer `402`), `docs/staff-roles-api-documentation.md` (billing is admin-only and not a grantable permission)
- [X] T083 [P] Create `docs/latest-changes-2026-12-01.md`: breaking changes (every hotel write can answer `402 subscription_inactive`; `contract_value_monthly` removed; margin shape and basis changed) and the new endpoints
- [X] T084 Update `CLAUDE.md`: request flow gains `subscription_active` after `not_suspended`; a new route that must work while read-only opts out and is added to `SubscriptionRouteInventoryTest`; add `Billing/` to the module table ("Plans, subscriptions, trial, orders"); add `app/Services/Billing` to the services row
- [X] T085 Mark the plan's Constitution Check row "MVP Boundary / rule 19" as citing constitution v3.0.1 (already done) and re-read every requirement FR-001…FR-034 against the tests, listing any not covered in a short note at the end of this file
- [X] T086 Write `tests/Feature/Billing/SubscriptionAuditTest.php`: each change in FR-030 (trial start, trial extension, plan choice, activation, upgrade, scheduled change, cancellation, resume, expiry, renewal, custom terms, version migration, mark paid, adjustment) writes exactly one event with the right actor kind (owner, super admin, system)
- [X] T087 Run `./vendor/bin/pint` and `composer test`; fix failures inside the changed modules, report any outside them
- [ ] T088 Walk the [quickstart.md](quickstart.md) scenarios 1–20 and the manual check on the dev database

---

## Dependencies & Execution Order

### Phase dependencies

- **Setup (1)** → **Foundational (2)** → every story.
- **US1 (3)** first: it creates the controller, policy, resource and super-admin subscription controller that later stories extend.
- **US2 (4)** depends on US1. **US3 (5)** depends on US2 (paying restores access) for US3-4 only; its middleware and AI refusal can start after Foundational.
- **US4 (6)** and **US5 (7)** depend on US2 (an active subscription). US5's renewal and US4's scheduled downgrade meet in `Subscriptions::renew()`: do US4 before T062.
- **US7 (8)** depends on US2; T071 can start after Foundational.
- **US6 (9)** depends on US2 and on T054 (the job).
- **US8 (10)** depends on US2 (amounts exist) and Foundational T015.
- **Polish (11)** last.

### Within each story

Tests first (see them fail) → services → controllers and routes → inventory entries → module test run.

### Parallel opportunities

- Phase 1: T003, T004.
- Phase 2: T005–T007 together; T010, T011 beside T008/T009; T016–T018 and T020 together after migrations.
- Each story's test tasks marked [P] can be written together (e.g. T029 + T030; T037 + T038; T046 + T047; T065 + T066).
- US3's T051–T052 (AI refusal) and T049–T050 (middleware) touch different files and can run in parallel.
- Docs T080–T083 in parallel.

### Parallel example: User Story 3

```text
T046 Write ReadOnlyAccountTest.php
T047 Write SubscriptionRouteInventoryTest.php
then
T049–T050 middleware + registration        ‖  T051–T052 AiRefusedException + AiCostContext
then
T054–T055 AdvanceSubscriptionsJob expiry and reminders
```

---

## Implementation Strategy

### MVP (sellable)

1. Phases 1–2.
2. US1 (trial), US2 (choose + mark paid), US3 (read-only). Stop and validate: a registered hotel gets a trial, the owner buys a plan, a super admin records the payment, an unpaid trial locks.
3. That is enough to sell with manual invoicing.

### Incremental after the MVP

4. US4 + US5: growth and recurring billing (needed before the first renewal date, one month after the first sale).
5. US7: catalogue endpoints and custom deals (until then, plans can be seeded by a migration-free seeder or tinker).
6. US6 and US8.
7. Polish, then SPEC-111 (credit ledger) consumes the events.

## Notes

- `[P]` tasks touch different files and depend on no unfinished task.
- Never edit an invariant test only to make it pass; extend its dataset or list instead.
- If Postgres is not reachable, stop and say so.

## Requirements coverage (T084, 2026-12-01)

Every FR-001…FR-034 has a test in `tests/Feature/Billing/`, `tests/Feature/AiPlatform/AiCostAttributionTest.php`, `tests/Feature/Superadmin/AccountAdministrationTest.php` or the invariants (`SubscriptionRouteInventoryTest`, `TenantIsolationTest`, `CostVisibilityTest`, `EntryPointInventoryTest`). Two partial points, by design:

- FR-013 "assign a plan at creation": a super admin assigns it after creating the account (`POST /accounts/{account}/subscription/plan`), as reworded in the spec.
- FR-023 "a hotel added mid-period": charged on the two paths that add a hotel to an existing account (super-admin creation and a hotel moved between accounts). `SeedBenchmarkVolumeCommand` is not charged.

T088 (manual walk on the dev database) is left for the owner: every quickstart scenario is covered by an automated test.

