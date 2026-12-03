---

description: "Task list for the AI credit ledger and enforcement"
---

# Tasks: AI Credit Ledger & Enforcement

**Input**: Design documents from `specs/035-ai-credit-ledger/`

**Prerequisites**: [plan.md](plan.md), [spec.md](spec.md), [research.md](research.md), [data-model.md](data-model.md), [contracts/credits-api.md](contracts/credits-api.md), [contracts/superadmin-credits-api.md](contracts/superadmin-credits-api.md), [quickstart.md](quickstart.md)

**Tests**: Included. `CLAUDE.md` and the constitution require them; [quickstart.md](quickstart.md) names what each must prove.

**Organization**: By user story, in the spec's priority order. Tables, models, enums and rates are foundational. The ledger service is built in US1 and extended by later stories.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: Can run in parallel (different files, no dependency on an unfinished task)
- **[Story]**: The user story in [spec.md](spec.md) this task belongs to

## Rules for every task

- Credit tables are account-level: no `BelongsToHotel`. Tenant reads go through the caller's account (`$user->hotel->hotelGroup`); another account's ids are `404`. Per-hotel rows are filtered to `$user->accessibleHotelIds()` (`null` means every hotel; `[]` means none, never collapse the two).
- Only `App\Services\Billing\CreditLedger` writes `credit_grants`, `credit_entries` and `credit_balances`. Every write runs in `DB::transaction()` and first locks the account's `credit_balances` row with `lockForUpdate()` ([R5](research.md#r5-spending-order-and-concurrency)).
- `credit_entries` rows are never updated or deleted. Credits are whole numbers (`bigint`). Never floats.
- Hotel-facing responses never carry provider cost, USD amounts, exchange rates, `rate` or `credit_rate_set_id` (FR-029).
- Platform events: `EventLogger::recordPlatform('billing.credits_<verb>', $subject, context: [...])`, with the super admin, owner or system as actor.
- Controllers stay thin and return `apiResponse()` with Resources.
- Feature tests: `uses(RefreshDatabase::class)`, API key in `beforeEach` (`putenv('API_KEY=test-api-key')` + `config(['app.api_key' => 'test-api-key'])`), records built with `Model::create([...])`, time moved with `$this->travelTo()`, AI faked with the `laravel/ai` fakes. Write each story's tests first and watch them fail.
- One test run at a time: `php artisan test tests/Feature/<Module> --parallel --processes=4`; several modules serially; `composer test` where a task says so. Zero tests reported is a failure.
- Run `./vendor/bin/pint` before proposing a commit. Commit only when asked.

---

## Phase 1: Setup

**Purpose**: Branch, baseline, config, messages

- [X] T001 Create and switch to branch `035-ai-credit-ledger` from `main`, carrying the untracked `specs/035-ai-credit-ledger/` folder and `.specify/feature.json`
- [X] T002 Check `docker ps -a`: use `hospitality-postgres` if it is running; otherwise `docker compose -f .postgres/compose.yaml up -d`, never touching `pilot-postgres` or the shared volume. Run `composer test` to record a passing baseline, and report existing failures rather than fixing them
- [X] T003 [P] Add to `config/billing.php`: `onboarding_credit_allowance` (`(int) env('BILLING_ONBOARDING_CREDIT_ALLOWANCE', 500)`), `onboarding_validity_months` (12), `manual_credit_validity_months` (12), `credit_alert_thresholds` (`[80, 100]`), `credits_guest_reply_seconds` (86400)
- [X] T004 [P] Add to `lang/en/billing.php`: `credits_exhausted` ("Your account is out of AI credits. The owner can buy a top-up or change plan."), `credits_exhausted_guest_reply` ("Thank you for your message. A member of our team will reply to you shortly."), `subscription_not_active` ("Choose a plan before buying a top-up."), `credits_below_zero` ("This would take the balance below zero."), `credits_threshold_80_title`/`_body`, `credits_threshold_100_title`/`_body` (100: optional AI has stopped and guest messages are passed to staff)
- [X] T005 [P] Create `lang/ar/billing.php` with `credits_exhausted_guest_reply` in Arabic (the guest-facing reply, [R7](research.md#r7-guest-replies-at-0-credits)); other keys stay English-only, per spec 034's justified deviation

---

## Phase 2: Foundational

**Purpose**: Enums, tables, models and rates that every story uses. **No story can start until this phase is done.**

### Enums

- [X] T006 [P] Create `app/Enums/CreditGrantSource.php` (`trial`, `plan_period`, `upgrade`, `topup`, `onboarding`, `manual`), `app/Enums/CreditScope.php` (`account`, `knowledge`) and `app/Enums/CreditEntryKind.php` (`grant`, `debit`, `expiry`, `repayment`, `adjustment_grant`, `adjustment_debit`)
- [X] T007 [P] Add `TOPUP = 'topup'` to `app/Enums/OrderKind.php`, `CREDITS_EXHAUSTED = 'credits_exhausted'` to `app/Enums/KnowledgeDocumentFailure.php` (not retryable, like `SUBSCRIPTION_INACTIVE`) and to `app/Enums/ProactiveSkipReason.php`
- [X] T008 [P] Add `isKnowledgeWork(): bool` to `app/Enums/MeterFeature.php`, true for `EMBEDDINGS_GENERATED` and `KNOWLEDGE_PAGES_READ` only, and `creditRateKey(): ?string`: the feature's own code for every `cost_driver`, `CreditRateSet::WHATSAPP_OUTBOUND` for `PROACTIVE_MESSAGES_SENT`, `null` otherwise ([R2](research.md#r2-which-meter-features-cost-credits))

### Migrations (dated `2026_12_02`, never edit a shipped one)

- [X] T009 Create `database/migrations/2026_12_02_000001_create_credit_tables.php` per [data-model.md](data-model.md#new-tables):
  - `credit_grants`: `hotel_group_id` fk restrictOnDelete; `hotel_id` fk nullable nullOnDelete ("set only for `onboarding`"); `source`, `scope` strings; nullable uuid morph `source`; `credits`, `remaining` bigint ("≥ 0", with check constraints); `starts_at`, `expires_at`; `expired_at` nullable; `idempotency_key` **unique**; `reason` text nullable; `created_by` fk users nullable nullOnDelete; timestamps. Plus a partial index `(hotel_group_id, scope, expires_at) WHERE expired_at IS NULL AND remaining > 0` and a partial index `(hotel_id) WHERE source = 'onboarding'`
  - `credit_entries`: `hotel_group_id` restrict, `hotel_id` nullable nullOnDelete, `kind`, `credits` bigint signed, `credit_grant_id` fk nullable, `debit_id` uuid nullable, `repays_entry_id` self-fk nullable, `meter_event_id` fk meter_events nullable restrictOnDelete, `feature_code` nullable, `quantity` bigint nullable, `rate` integer nullable, `credit_rate_set_id` uuid nullable, `actor_id` fk users nullable, `reason` text nullable, `occurred_at`, `created_at` only. Unique `(meter_event_id, credit_grant_id)`; partial unique `(meter_event_id) WHERE credit_grant_id IS NULL`; partial unique `(credit_grant_id) WHERE kind = 'expiry'`; check `kind <> 'debit' OR meter_event_id IS NOT NULL`; indexes `(hotel_group_id, occurred_at)`, `(hotel_group_id, hotel_id, occurred_at)`, and `(hotel_group_id) WHERE kind = 'debit' AND credit_grant_id IS NULL`
  - `credit_balances`: `hotel_group_id` uuid primary key fk cascadeOnDelete; `balance` bigint; `overdraft` bigint default 0 ("≥ 0"); `period_key` string; `period_started_at`; `period_opening_balance` bigint; `period_granted` bigint default 0; `alert_arm` integer default 0; `updated_at`
- [X] T010 [P] Create `database/migrations/2026_12_02_000002_create_credit_alerts_table.php`: `id`, `hotel_group_id` fk cascade, `period_key`, `threshold` smallint ("`80` or `100`"), `arm` integer, `sent_at`; unique `(hotel_group_id, period_key, threshold, arm)`
- [X] T011 [P] Create `database/migrations/2026_12_02_000003_create_notifications_table.php`: Laravel's standard table with a **uuid** morph (`$table->uuid('id')->primary(); $table->string('type'); $table->uuidMorphs('notifiable'); $table->jsonb('data'); $table->timestamp('read_at')->nullable(); $table->timestamps();`) and an index `(notifiable_type, notifiable_id, read_at)`
- [X] T012 [P] Create `database/migrations/2026_12_02_000004_add_topup_to_orders_table.php`: `orders.topup_pack_id` uuid nullable fk `topup_packs` restrictOnDelete, `orders.topup_terms` jsonb nullable (`{credits, validity_months, name}`)

### Models

- [X] T013 [P] Create `app/Models/CreditGrant.php`: `HasUuids`, string key, enum casts for `source` and `scope`, datetime casts; `$fillable` without `remaining` and `expired_at`; relations `account()`, `hotel()`, `source()` morph, `entries()`; `scopeSpendable(Builder $q, CarbonInterface $at)` = `expired_at IS NULL AND remaining > 0 AND expires_at > $at`
- [X] T014 [P] Create `app/Models/CreditEntry.php`: `HasUuids`, `Filterable`, `const UPDATED_AT = null`, `kind` enum cast, and model events that throw `DomainRuleException` on `updating` and `deleting` (the ledger is immutable, FR-002); relations `grant()`, `hotel()`, `meterEvent()`, `actor()`
- [X] T015 [P] Create `app/Models/CreditBalance.php` (primary key `hotel_group_id`, non-incrementing string key, `const CREATED_AT = null`) and `app/Models/CreditAlert.php`
- [X] T016 [P] Add `creditBalance()` (hasOne), `creditGrants()` and `creditEntries()` (hasMany) to `app/Models/HotelGroup.php`; add `topupPack()` (belongsTo) and an `array` cast for `topup_terms` to `app/Models/Order.php`

### Rates

- [X] T017 Create `app/Services/Billing/CreditRates.php`: `for(HotelGroup $account): array{rates: array<string,int>, credit_rate_set_id: ?string}`. It returns the subscription's `terms['credit_rates']` and its set id when the subscription has terms; otherwise the latest published `CreditRateSet` (trials, [R3](research.md#r3-which-rates-apply)); otherwise every rate is 0 with a null id. Memoize per account for the request or job
- [X] T018 Run `php artisan test tests/Feature/Billing --parallel --processes=4` (`RefreshDatabase` migrates the testing database). Never run `migrate:fresh` or any `--env=testing` artisan command by hand: there is no `.env.testing`, so it would hit the dev database

**Checkpoint**: Schema and models are in place; stories can begin.

---

## Phase 3: User Story 1 - Credits are granted and spent (Priority: P1) 🎯 MVP

**Goal**: Trial, period and upgrade grants are recorded from spec 034's events, and every cost-driver meter event is debited once, at the account's rates.

**Independent Test**: Start a trial with 200 credits, run a guest reply (rate 1) and a recommendation generation (rate 2): the balance is 197 and the three entries add up to it.

### Tests for User Story 1

- [X] T019 [P] [US1] Write `tests/Feature/Billing/CreditGrantTest.php`: a new account gets a `trial` grant equal to `trial_credit_allowance`, expiring at `trial_ends_at`, plus a `credit_balances` row; activation creates a `plan_period` grant equal to `included_credits`, expiring at `period.ends_at`, and expires the trial grant at activation even on day 5 (clarification 2026-12-02); a renewal creates a new period grant; an upgrade creates an `upgrade` grant of the announced difference, expiring after 12 months; dispatching any event twice records one grant (FR-004)
- [X] T020 [P] [US1] Write `tests/Feature/Billing/CreditDebitTest.php`: the independent test above; a replayed meter idempotency key adds no debit (FR-013); a rate of 0 writes no entry; value signals and seats are never debited; a debit copies `feature_code`, `quantity`, `rate`, `credit_rate_set_id` and `hotel_id` (FR-015); a trial debits at the latest published rate set; subscription snapshot rates win over a newer published set (FR-012); a debit that throws is reported and the meter event still commits
- [X] T021 [P] [US1] Write `tests/Feature/Billing/CreditLedgerRebuildTest.php`: after a mixed sequence (grants, debits, an overdraft, a repayment, an expiry), `CreditLedger::rebuild($account)` reproduces every grant's `remaining` and the cached `balance` and `overdraft` exactly (FR-003, SC-001)

### Implementation for User Story 1

- [X] T022 [US1] Create `app/Services/Billing/CreditLedger.php` with the private core: `lockBalance(HotelGroup)` (creates the row if it is missing, then `lockForUpdate()`); `grant(HotelGroup, CreditGrantSource, CreditScope, int $credits, CarbonInterface $startsAt, CarbonInterface $expiresAt, string $idempotencyKey, ?Model $source, ?Hotel $hotel, ?User $by, ?string $reason): CreditGrant`, which returns the existing grant on a duplicate key, writes the `grant` entry, updates the balance cache, adds the credits to `period_granted` for every account-scope grant except `trial` and `plan_period` (those set the period fields in T027), and repays any overdraft first (see T024); and `refreshBalance()`
- [X] T023 [US1] Add `CreditLedger::debitFor(MeterEvent $event): void`. Resolve the rate key via `MeterFeature::creditRateKey()` and the rate via `CreditRates::for()`, and return when either is null or 0. Lock the balance, then draw `rate × quantity` in spend order ([R5](research.md#r5-spending-order-and-concurrency)): for `isKnowledgeWork()` features the spending hotel's spendable onboarding grant first; then the current plan or trial grant; then the other spendable account grants ordered by `expires_at, created_at`; any remainder is an overdraft entry with no grant. Grants spendable at `$event->occurred_at` only. Write one `debit` entry per part with a shared `debit_id`, decrement each grant's `remaining`, update `balance` and `overdraft`
- [X] T024 [US1] In `CreditLedger::grant()`, for `account`-scope grants with `overdraft > 0`: write a `repayment` entry against the new grant for `min(overdraft, credits)` with `repays_entry_id` pointing at the oldest unrepaid overdraft entries, reduce the grant's `remaining` and the cached `overdraft`, and leave `balance` unchanged (FR-014a, [R4](research.md#r4-ledger-shape-grants-entries-and-a-balance-row))
- [X] T025 [US1] Add `CreditLedger::rebuild(HotelGroup): array{balance:int, overdraft:int, grants: array<string,int>}`, which recomputes everything from `credit_entries` alone per the invariants in [data-model.md](data-model.md#state-and-rules), and `CreditLedger::rebuildMatches(HotelGroup): bool`
- [X] T026 [US1] Hook the debit into `app/Services/Metering/MeteringService.php::record()`: inside the existing transaction, after `MeterEvent::create()` and the counter bump, call `app(CreditLedger::class)->debitFor($event)` inside a nested `DB::transaction()` (a savepoint) wrapped in `try/catch (Throwable)` that calls `report()` and never rethrows ([R1](research.md#r1-where-a-debit-is-recorded))
- [X] T027 [US1] Create `app/Listeners/Billing/GrantCreditsFromBilling.php` with `trialStarted(TrialStarted)` (key `trial:{subscription}`), `periodStarted(SubscriptionPeriodStarted)` (key `period:{period}`; when `activation` is true, first expire the unexpired trial grant at `period.starts_at` through `CreditLedger::expire()`), and `upgraded(SubscriptionUpgraded)` (key `upgrade:{order}`, expiring at `$creditsExpireAt`). Run synchronously, not queued. On each plan or trial grant, after `grant()` returns, set `credit_balances.period_key`, `period_started_at`, `period_opening_balance` (the balance after the grant) and `period_granted` (the grant's credits); this is the only place that resets the period fields
- [X] T028 [US1] Register the three listeners in `app/Providers/AppServiceProvider.php` with `Event::listen(...)`, beside the existing listeners
- [X] T029 [US1] Add `CreditLedger::expire(CreditGrant, CarbonInterface $at, ?string $reason = null): void` (used by T027 and US3): under the lock, write one `expiry` entry for exactly `remaining`, set `remaining = 0` and `expired_at`, update the balance, then call `CreditAlerts::check()` (an expiry can reach 0; wired in T066); a no-op when it is already expired or `remaining = 0`
- [X] T030 [US1] Update `database/seeders/DatabaseSeeder.php`: `WithoutModelEvents` mutes Eloquent events only, so the seeder's existing `startTrial()` call still fires `TrialStarted` and the listener grants the trial; add nothing for that. Seed one published `CreditRateSet` with D20's example rates (`ai_messages` 1, `recommendations_generated` 2, `ai_insights_generated` 5, `embeddings_generated` 1, `knowledge_pages_read` 1, `guest_memory_extractions` 1, `whatsapp_outbound` 0) if none exists
- [X] T031 [US1] Run `php artisan test tests/Feature/Billing --parallel --processes=4`, then `php artisan test tests/Feature/AiPlatform tests/Feature/Concierge tests/Feature/Knowledge tests/Feature/Recommendations` (metering callers), all green

**Checkpoint**: Balances move with real usage.

---

## Phase 4: User Story 2 - Optional AI stops at 0; guests are never left silent (Priority: P1)

**Goal**: At a balance of 0 or below, optional AI is refused before any provider call, the guest gets a fixed reply and an escalation, and non-AI work keeps working.

**Independent Test**: Bring an account to 0. The advisor answers `402 credits_exhausted`. A guest WhatsApp message gets the fixed reply and an escalation, with no AI call. Creating a reservation succeeds.

### Tests for User Story 2

- [X] T032 [P] [US2] Write `tests/Feature/AiPlatform/AiAdvisorCreditsTest.php`: at 0, `POST /api/ai-advisor/chat` returns `402` with `body.reason = credits_exhausted` and `__('billing.credits_exhausted')`, the AI run is recorded `refused` with reason `credits_exhausted`, and the agent fake received no prompt; with the balance at −1, still refused; the spend ceiling and read-only refusals still return `503`; after a grant lifts the balance above 0, the next turn works (US2-5)
- [X] T033 [P] [US2] Write `tests/Feature/Concierge/WhatsAppCreditsExhaustedTest.php`: at 0, two guest messages within 24 hours give one fixed reply (in Arabic when `preferred_language` is `ar`), both messages stored, one open escalation with the second message appended, no AI call, no meter event, no debit; a third message after 25 hours gets the reply again; a message from an unknown sender gets the reply once per 24 hours and no escalation; an action already running when the balance hits 0 finishes and is debited in full (FR-021)
- [X] T034 [P] [US2] Write `tests/Feature/Billing/OptionalAiRefusalTest.php`: at 0, `CreateAiInsightsJob`, `GenerateActivityRecommendationsJob` and `ExtractGuestMemoriesJob` end without retry or failure (`EndWhenAiRefused`), each records a refused run with `credits_exhausted`, and none prompts a provider; a nested context inside an admitted run is not rechecked
- [X] T035 [P] [US2] Write `tests/Feature/Knowledge/KnowledgeCreditsTest.php`: account at 0 with onboarding credits left, indexing runs and draws only from onboarding; with onboarding used up, the document is `failed` with `failure = credits_exhausted` and is not retried; after a grant, `POST /api/knowledge-documents/{id}/reindex` indexes it; `SyncKnowledgeChunksJob` follows the same rule
- [X] T036 [P] [US2] Write `tests/Feature/Recommendations/ProactiveCreditsTest.php`: at 0, `SendProactiveMessageJob` sends nothing and records `skip_reason = credits_exhausted`; with credits, it sends and debits `whatsapp_outbound × 1` (clarification: hotel-started messages only)
- [X] T037 [P] [US2] Write `tests/Feature/Invariants/CreditsNeverBlockTest.php`: with the account at −5, a named dataset of non-AI entry points each succeeds, and the test fails by name if any is refused (FR-020, SC-003): create a reservation, check in, check out, create a booking, create a task, update a room, a housekeeping update, a reservation import upload, an export, and an inbound WhatsApp webhook stored

### Implementation for User Story 2

- [X] T038 [US2] Create `app/Exceptions/CreditsExhaustedException.php` extending `AiRefusedException`: constructor takes `HotelGroup $account`; `reason()` returns `'credits_exhausted'`; `publicMessage()` returns `__('billing.credits_exhausted')`; the message never names cost
- [X] T039 [US2] Create `app/Services/Billing/CreditBalances.php`: `available(HotelGroup, ?CarbonInterface $at = null): int` = Σ `remaining` of spendable `account` grants − cached `overdraft`, through the partial index; `onboardingAvailable(Hotel): int`; `allows(HotelGroup $account, ?Hotel $hotel, AiAgentName $agent): bool`, which is true when `available > 0`, or when `$agent` is `DOCUMENT_VISION` or `KNOWLEDGE` and `onboardingAvailable($hotel) > 0`
- [X] T040 [US2] In `app/Support/Ai/AiCostContext.php::for()`, for the outermost context only, after the read-only check and before the spend ceiling: when `$account` is set and `! CreditBalances::allows($account, $hotel, $agent)`, record `AiRun::refused($agent, $kind, $hotel, $actedFor, $conversationId, 'credits_exhausted')` and throw `CreditsExhaustedException` (FR-017, FR-018, [R6](research.md#r6-the-0-credit-refusal)). Update the docblock's `@throws`
- [X] T041 [US2] In `app/Http/Controllers/AiPlatform/AiAdvisorController.php`, catch `CreditsExhaustedException` before `AiRefusedException` and return `apiResponse($e->publicMessage(), 402, ['reason' => $e->reason()])`, without storing the turn
- [X] T042 [US2] In `app/Jobs/ProcessInboundWhatsAppMessageJob.php`, catch `CreditsExhaustedException` before `AiRefusedException` ([R7](research.md#r7-guest-replies-at-0-credits)): when a guest and hotel are known, call `GuestRequestService::escalate($guest, $hotel, $reservation, 'credits_exhausted')`; return the fixed reply `__('billing.credits_exhausted_guest_reply', [], $guest?->preferred_language === 'ar' ? 'ar' : 'en')` only when `Cache::add('credits-reply:'.$hotelId.':'.$this->phoneNumber, 1, config('billing.credits_guest_reply_seconds'))` succeeds, otherwise no reply; record no meter event
- [X] T043 [US2] In `app/Jobs/IndexKnowledgeDocumentJob.php` and `app/Jobs/SyncKnowledgeChunksJob.php`, map `CreditsExhaustedException` to `KnowledgeDocumentFailure::CREDITS_EXHAUSTED` with its public message, not retryable, beside the existing `SUBSCRIPTION_INACTIVE` mapping
- [X] T044 [US2] In `app/Jobs/SendProactiveMessageJob.php`, at job start, after the suspension check: when `CreditBalances::available($account) <= 0`, mark the message skipped with `ProactiveSkipReason::CREDITS_EXHAUSTED` and return
- [X] T045 [US2] Add `credits_exhausted` to any refusal-reason dataset in `tests/Feature/AiPlatform/` that lists `spend_ceiling` and `subscription_inactive` (extend the dataset only)
- [X] T046 [US2] Run `php artisan test tests/Feature/AiPlatform tests/Feature/Concierge tests/Feature/Knowledge tests/Feature/Recommendations tests/Feature/Billing`, all green

**Checkpoint**: Credits are a real limit. With US1, this is the MVP.

---

## Phase 5: User Story 3 - Credits expire and are spent in the right order (Priority: P2)

**Goal**: Plan credits expire at period end, top-up and upgrade credits after 12 months, spent plan-first and then soonest expiry first.

**Independent Test**: Grant 100 plan credits and a 500-credit top-up and spend 120: the plan grant is at 0 and the top-up at 480. At period end, there is one expiry entry for what was unspent.

### Tests for User Story 3

- [X] T047 [P] [US3] Write `tests/Feature/Billing/CreditSpendOrderTest.php`: plan first, then by soonest expiry, ties by creation; knowledge work spends onboarding first; overdraft at balance 1 with a cost of 2 gives −1, and the next grant writes a repayment of 1 and is reduced by 1; two debits at the same moment with 1 credit left both finish (balance −1); a debit after a grant's `expires_at` doesn't draw from it, even before the expiry job ran
- [X] T048 [P] [US3] Write `tests/Feature/Billing/CreditExpiryTest.php`: `ExpireCreditGrantsJob` writes exactly one expiry entry for the remainder, and running it twice adds nothing; a renewal leaves the old plan grant to expire and keeps top-ups and upgrades; a trial that expires unconverted loses its trial credits; a downgrade at renewal keeps top-ups (US3-5); grants of a read-only account still expire on schedule

### Implementation for User Story 3

- [X] T049 [US3] Create `app/Jobs/Billing/ExpireCreditGrantsJob.php`: `onQueue(QueueLane::DEFAULT->value)` in the constructor, `$timeout` 300, `ShouldBeUnique`. Select grants with `expired_at IS NULL AND remaining > 0 AND expires_at <= now()` in chunks, grouped by account, and call `CreditLedger::expire()` for each inside `TenantContext::withoutScope()` with a reason comment (account-level work, `cross_hotel`)
- [X] T050 [US3] Schedule it in `routes/console.php`: `Schedule::job(new ExpireCreditGrantsJob)->everyFifteenMinutes()->withoutOverlapping();` beside `AdvanceSubscriptionsJob`
- [X] T051 [US3] Register the job in `tests/Inventory/entry_points.php` and in the datasets of `tests/Feature/Invariants/QueueLaneTest.php`, `JobTenantIsolationTest.php` and `JobSuspensionInventoryTest.php` the way `AdvanceSubscriptionsJob` is listed (extend the lists; don't edit the assertions)
- [X] T052 [US3] Run `php artisan test tests/Feature/Billing --parallel --processes=4`

---

## Phase 6: User Story 4 - Admins see their balance and usage in credits (Priority: P2)

**Goal**: Admins read the balance, history and usage in credits, filtered to the hotels they can reach, never seeing cost.

**Independent Test**: For an account with usage in two hotels, the owner's usage totals per action and per hotel add up to the period's debits, and no cost field appears anywhere.

### Tests for User Story 4

- [X] T053 [P] [US4] Write `tests/Feature/Billing/CreditVisibilityTest.php` against [contracts/credits-api.md](contracts/credits-api.md): `GET /api/credits`, `/credits/entries` (filters, pagination, `-occurred_at` default) and `/credits/usage` (current period, a period id, from/to) for the owner. An admin who reaches hotel A only sees the total and account grants, but no hotel B debits, usage or onboarding, and gets `complete: false`. An employee with every staff permission gets `403` on all three. No response anywhere in the JSON has a key matching `cost|usd|exchange|rate|credit_rate_set_id` (SC-006)
- [X] T054 [P] [US4] Extend `tests/Feature/Invariants/TenantIsolationTest.php`: another account's credits, entries and usage are never returned, and an entry id from another account is never listed

### Implementation for User Story 4

- [X] T055 [US4] Create `app/Policies/CreditPolicy.php` with `view(User, HotelGroup)`: an admin or the owner of the account; `false` for employees whatever their role. No `Permission` case (credits are admin-only, CLAUDE.md item 4). Register it via `Gate::define` or a policy mapping the way `SubscriptionPolicy` is registered
- [X] T056 [P] [US4] Create `app/Http/Resources/Billing/CreditBalanceResource.php`, `CreditEntryResource.php` and `CreditUsageResource.php` with exactly the fields in [contracts/credits-api.md](contracts/credits-api.md): `state` is `available`, `low` (≥ 80 % used) or `exhausted` (balance ≤ 0); `label` comes from `MeterFeature::label()`; no `rate`, `credit_rate_set_id`, `meter_event_id` or cost
- [X] T057 [US4] Create `app/Services/Billing/CreditUsage.php`: `forPeriod(HotelGroup, CarbonInterface $from, CarbonInterface $to, ?array $hotelIds): array`, which sums debit entries grouped by `feature_code` and by `hotel_id`, restricted to `$hotelIds` when not null, and returns `complete = $hotelIds === null || it covers every hotel of the account`; `periodBounds(HotelGroup, string $period)` resolves `current`, a period id, or the trial window
- [X] T058 [US4] Create `app/Http/Controllers/Billing/CreditController.php` with `show`, `entries` (`GenericIndexRequest` + `GenericQuery::apply()`, entries of reachable hotels plus entries with no hotel) and `usage`. Each authorizes `view` on the account, filters per-hotel data with `$user->accessibleHotelIds()` (owner: `null`), and returns `apiResponse()` with the resources
- [X] T059 [US4] Add the routes to `routes/api.php` beside `/subscription`: `GET /credits`, `GET /credits/entries`, `GET /credits/usage`
- [X] T060 [US4] Add the three routes to `tests/Inventory/entry_points.php` (or let `CrossTenantRouteTest` drive them, whichever the inventory requires), then run `php artisan test tests/Feature/Billing --parallel --processes=4`

---

## Phase 7: User Story 5 - Admins are warned before credits run out (Priority: P2)

**Goal**: The owner and every admin get one notice by mail and in-app at 80 % and at 0, and read them in a new notification list.

**Independent Test**: Grant 100 and spend 80: one 80 % notice each. Spend 20 more: one 100 % notice each. Spending further sends nothing.

### Tests for User Story 5

- [X] T061 [P] [US5] Write `tests/Feature/Billing/CreditAlertTest.php` with `Notification::fake()`: crossing 80 % sends `CreditThresholdNotification` once to the owner and to each admin of each hotel of the account (not to employees, and not to another account), through `mail` and `database`; reaching 0 sends the 100 % notice once; two debits crossing together send once; a grant that lifts the account above 80 % re-arms it; a new period re-arms both; an expiry that brings the balance to 0 sends the 100 % notice; a period with 0 available credits sends no 80 % notice; a mail failure still stores the database notification and never rolls back the debit (FR-024b)
- [X] T062 [P] [US5] Write `tests/Feature/Core/NotificationControllerTest.php`: `GET /api/notifications` lists only the caller's own, newest first, with `meta.unread_count` and `filter[unread]=1`; `POST /api/notifications/{id}/read` on another user's id is `404`; `read-all` returns `updated`; both work for a read-only (expired) account; during impersonation the list works and both writes are `403`; it works without `X-Hotel-Id`

### Implementation for User Story 5

- [X] T063 [US5] Create `app/Notifications/CreditThresholdNotification.php`: `ShouldQueue`, `afterCommit()`, `onQueue(QueueLane::DEFAULT->value)`, `via()` returning `['mail', 'database']`, `toMail()` from the `billing.credits_threshold_*` strings, and `toArray()` returning `{type: 'credits.threshold', title, body, threshold, balance, account_id}`
- [X] T064 [US5] Create `app/Services/Billing/CreditAlerts.php`: `check(HotelGroup, CreditBalance $locked)`, called by `CreditLedger` after each debit and grant inside the lock. `used = Σ debits since period_started_at`; `available = period_opening_balance + (period_granted − the period grant)`; for 80 (`used ≥ 0.8 × available`, skipped when `available ≤ 0`) and 100 (`balance ≤ 0`), insert a `credit_alerts` row keyed `(account, period_key, threshold, alert_arm)` with `insertOrIgnore`, and when a row was inserted, dispatch the notification to recipients after commit (`DB::afterCommit`). On a grant that lifts the account back above a threshold, increment `alert_arm` ([R10](research.md#r10-notices-at-80--and-100-))
- [X] T065 [US5] Add `HotelGroup::creditAlertRecipients(): Collection<User>`: the owner plus every user with role `admin` whose home or member hotel belongs to the account, deduplicated, excluding suspended users
- [X] T066 [US5] Call `CreditAlerts::check()` from `CreditLedger::debitFor()`, `grant()`, `expire()` and the adjustment paths
- [X] T067 [P] [US5] Create `app/Http/Resources/Core/NotificationResource.php` (`id`, `type`, `title`, `body`, `data`, `read_at`, `created_at`) and `app/Http/Controllers/Core/NotificationController.php` (`index` paginated with `unread_count` in the meta, `read`, `readAll`), always through `$request->user()->notifications()`
- [X] T068 [US5] Add the routes to `routes/api.php`: `GET /notifications` (`withoutMiddleware('hotel_choice')`); `POST /notifications/read-all` and `POST /notifications/{id}/read` (`withoutMiddleware(['hotel_choice', 'subscription_active'])`, `middleware('not_impersonating')`). Put `read-all` above `{id}/read`
- [X] T069 [US5] List the two write routes in `tests/Feature/Invariants/SubscriptionRouteInventoryTest.php`'s allowed opt-outs, and the three routes in `tests/Inventory/entry_points.php`; run `php artisan test tests/Feature/Billing tests/Feature/Core`

---

## Phase 8: User Story 6 - The owner buys a top-up pack (Priority: P2)

**Goal**: The owner of an active account buys a pack as an order, and its credits are granted once when it is paid.

**Independent Test**: The owner buys a 500-credit pack: an order exists and the balance is unchanged. A super admin marks it paid: one 500-credit grant, valid 12 months.

### Tests for User Story 6

- [X] T070 [P] [US6] Write `tests/Feature/Billing/TopupPurchaseTest.php` against [contracts/credits-api.md](contracts/credits-api.md#post-subscriptiontopups): `GET /api/topup-packs` lists published packs; the owner of an active account gets `201` with a `topup` order (net = pack price, VAT at `billing.vat_rate`, pack currency, `topup_terms` copied) and no grant; marking it paid grants once, expiring `validity_months` after payment; a second `mark-paid` with the same reference is a no-op; trial and expired accounts get `409 subscription_not_active`; a non-owner admin or an employee gets `403`; impersonation gets `403`; an unpublished pack gets `422`; a voided order grants nothing; editing the pack later doesn't change the order or the grant; a top-up repays an overdraft first

### Implementation for User Story 6

- [X] T071 [US6] Add `Orders::forTopup(Subscription, TopupPack, User $by): Order` to `app/Services/Billing/Orders.php`: no lines, `net_minor = price_minor`, VAT as `build()` computes it, `currency` = the pack's, `service_from = service_to = now()`, `topup_pack_id`, `topup_terms = {credits, validity_months, name}`, and a fresh idempotency key `topup:{uuid}`. Allow `build()` to take a net amount when `$lines` is empty
- [X] T072 [US6] In `app/Services/Billing/SubscriptionPayments.php::confirmPaid()`, after the order is marked paid: when `kind === OrderKind::TOPUP`, call `CreditLedger::grantTopup($order)` in the same transaction. Add `grantTopup()` to `CreditLedger`: source `topup`, scope `account`, credits from `topup_terms`, expires `paid_at + validity_months`, key `topup:{order_id}`
- [X] T073 [US6] Add `buyTopup(User, HotelGroup)` to `app/Policies/CreditPolicy.php`: true only when `$user->isOwner()` for that account
- [X] T074 [US6] Create `app/Http/Requests/Billing/BuyTopupRequest.php` (`topup_pack_id` required uuid) and `app/Http/Controllers/Billing/TopupController.php` with `packs` (published packs; a resource with `id`, `name`, `credits`, `price_minor`, `currency`, `validity_months`) and `store`: authorize `buyTopup`; refuse `409` with `body.reason = subscription_not_active` unless the state is `active`; refuse `422` for a pack that isn't `published`; otherwise create the order, write `billing.credits_topup_ordered`, and return the order resource with `201`
- [X] T075 [US6] Add the routes to `routes/api.php`: `GET /topup-packs`, and `POST /subscription/topups` with `middleware('not_impersonating')`; add both to `tests/Inventory/entry_points.php`; run `php artisan test tests/Feature/Billing --parallel --processes=4`

---

## Phase 9: User Story 7 - New hotels get an onboarding allowance (Priority: P3)

**Goal**: Each new hotel gets 500 credits for knowledge processing, valid 12 months, spent before account credits for knowledge work only.

**Independent Test**: Create a hotel and index a document costing 30: the onboarding allowance drops by 30 and the account balance doesn't change.

### Tests for User Story 7

- [X] T076 [P] [US7] Write `tests/Feature/Billing/OnboardingAllowanceTest.php`: a hotel created through `POST /api/superadmin/...` hotel creation and through registration gets one `onboarding` grant (`knowledge` scope, `hotel_id` set, `billing.onboarding_credit_allowance`, expiring 12 months after creation); knowledge work spends it first and the remainder from the account; other AI never touches it; deleting the hotel expires its remainder; moving it to another account expires the remainder; a new hotel gets its own; the balance shows it per hotel and separately (US7-5)

### Implementation for User Story 7

- [X] T077 [US7] Add `CreditLedger::grantOnboarding(Hotel): CreditGrant` (source `onboarding`, scope `knowledge`, key `onboarding:{hotel_id}`, expires `created_at + onboarding_validity_months`) and `expireOnboarding(Hotel, string $reason)`
- [X] T078 [US7] In `app/Models/Hotel.php::booted()`, call `grantOnboarding()` in the existing `created` hook, `expireOnboarding($hotel, 'hotel_deleted')` in `deleted`, and `expireOnboarding(..., 'hotel_moved')` in `updated` when `hotel_group_id` changed. Each call is wrapped so a ledger error is reported and never blocks the hotel write
- [X] T079 [US7] In `database/seeders/DatabaseSeeder.php`, call `grantOnboarding()` for every seeded hotel (model events are off there)
- [X] T080 [US7] Run `php artisan test tests/Feature/Billing tests/Feature/Core tests/Feature/Superadmin`

---

## Phase 10: User Story 8 - A super admin adjusts and audits credits (Priority: P3)

**Goal**: Super admins add and remove credits with a reason, read any account's ledger, list accounts by balance, and reconcile meter events, debits and AI usage logs.

**Independent Test**: Add 100 and remove 30, both with reasons and the super admin as actor. Drop one debit on purpose: reconciliation lists it as `meter_without_debit`.

### Tests for User Story 8

- [X] T081 [P] [US8] Write `tests/Feature/Superadmin/CreditAdministrationTest.php` against [contracts/superadmin-credits-api.md](contracts/superadmin-credits-api.md): adjustments (positive with a default 12-month expiry, negative drawn in spend order, `422 below_zero` with `body.balance`, `422` without a reason or with 0, `billing.credits_adjusted` event with the actor); the full ledger includes `rate`, `meter_event_id` and `actor`; `/credits/accounts` filters `at_or_below_zero` and `below_percent`, and sorts; reconciliation reports each mismatch type (create a meter event with the debit hook disabled for `meter_without_debit`; an AI run with usage logs and no meter event for `usage_without_meter`; no rates for `unpriced`), `balance.matches`, a 92-day maximum range and the 500-row cap with `truncated`; a hotel admin's token gets `403` on every route

### Implementation for User Story 8

- [X] T082 [US8] Add `CreditLedger::adjust(HotelGroup, int $credits, string $reason, User $by, ?CarbonInterface $expiresAt = null)`. Positive: a `manual` grant (key `manual:{uuid}`, default expiry `manual_credit_validity_months`) with an `adjustment_grant` entry, repaying any overdraft. Negative: refuse with `DomainRuleException` `422` (`reason: below_zero`, `balance`) when `available < |credits|`; otherwise draw like a debit, writing `adjustment_debit` entries. Write `billing.credits_adjusted` in both cases
- [X] T083 [US8] Create `app/Services/Billing/CreditReconciliation.php`: `for(HotelGroup, CarbonInterface $from, CarbonInterface $to): array`, computed on request per [R9](research.md#r9-reconciliation): per cost-driver feature, metered quantity, expected credits, debited credits and succeeded AI runs; mismatches `meter_without_debit`, `amount_mismatch`, `unpriced` and `usage_without_meter` (only for the agents that meter per run: concierge, admin advisor, insights, guest memory); capped at 500 with `truncated`; plus `balance: {cached, rebuilt, matches}` from `CreditLedger::rebuild()`
- [X] T084 [P] [US8] Create `app/Http/Requests/Superadmin/Billing/CreditAdjustmentRequest.php` (`credits` required integer, not 0; `reason` required string max 500; `expires_at` nullable date, after today, prohibited when `credits < 0`) and `CreditReconciliationRequest.php` (`from`, `to` required dates, `to` ≥ `from`, at most 92 days apart)
- [X] T085 [US8] Create `app/Http/Controllers/Superadmin/AccountCreditController.php` with `show`, `entries` (with `rate`, `credit_rate_set_id`, `meter_event_id`, `actor`), `adjust`, `reconciliation` and `accounts` (balances joined with accounts and subscription state; filters `at_or_below_zero` and `below_percent` on `used_percent`; sort `balance`, `-balance`, `used_percent`), returning plain arrays or super-admin resources as `Superadmin\AccountSubscriptionController` does
- [X] T086 [US8] Add the routes to `routes/superadmin.php` in the billing block, with no extra group: `GET /accounts/{account}/credits`, `GET /accounts/{account}/credits/entries`, `POST /accounts/{account}/credits/adjustments`, `GET /accounts/{account}/credits/reconciliation`, `GET /credits/accounts`; add them to `tests/Inventory/entry_points.php` as the other super-admin billing routes are; run `php artisan test tests/Feature/Superadmin tests/Feature/Billing`

---

## Phase 11: Polish & Cross-Cutting Concerns

- [X] T087 [P] Create `docs/credits-api-documentation.md` (balance, entries, usage, top-ups, refusal outcomes) from [contracts/credits-api.md](contracts/credits-api.md)
- [X] T088 [P] Create `docs/notifications-api-documentation.md`
- [X] T089 [P] Update `docs/superadmin-billing-api-documentation.md` with the five credit routes, `docs/subscriptions-api-documentation.md` with the `topup` order kind, and the AI advisor, knowledge-documents and proactive-messages docs with the `credits_exhausted` outcomes
- [X] T090 [P] Update `docs/staff-roles-api-documentation.md`: credits and top-ups are admin- and owner-only, not grantable permissions
- [X] T091 [P] Create `docs/latest-changes-2026-12-02.md`: the advisor's new `402 credits_exhausted` (clients must branch on `body.reason`, because `402` also means `subscription_inactive`), `KnowledgeDocumentFailure::credits_exhausted`, `ProactiveSkipReason::credits_exhausted`, the guest fixed reply and escalation, the new notification list, and the new credit routes
- [X] T092 Update `CLAUDE.md`: the `Billing/` row of the module table gains credits, top-ups and credit notices; a cost-driver meter is debited automatically (add `creditRateKey()` for a new one); credits are checked in `AiCostContext::for()` (outermost context); `CreditsNeverBlockTest` guards non-AI work; only `CreditLedger` writes the credit tables
- [X] T093 Extend `tests/Feature/Invariants/CostVisibilityTest.php` (its dataset, not its assertions) with the hotel credit routes, if it enumerates hotel-facing responses
- [X] T094 Run `./vendor/bin/pint`, then `composer test` (full parallel run with the invariants); fix failures inside this feature, and report failures elsewhere instead of editing unrelated code
- [X] T095 Requirements coverage check: map FR-001…FR-033 (with FR-014a, FR-024a, FR-024b) and SC-001…SC-007 to a test, and note any partial point at the end of this file
- [X] T096 Mark `specs/035-ai-credit-ledger/plan.md` with an "As built" table for any difference from the plan, as spec 034 did

---

## Dependencies & Execution Order

### Phase dependencies

- **Setup (1)** → **Foundational (2)** → stories.
- **US1 (3)** is the base of every story: the ledger, grants and debits.
- **US2 (4)** depends on US1 (the balance it checks).
- **US3 (5)** depends on US1 (`expire()` and the spend order of T023). Its tests can be written after Foundational.
- **US4 (6)** depends on US1. It can run in parallel with US2 and US3.
- **US5 (7)** depends on US1 (it hooks into the ledger). The notification list (T062, T067–T068) can be built right after Foundational.
- **US6 (8)** depends on US1.
- **US7 (9)** depends on US1. Its spend rule is already in T023, so it adds only the grants and hooks.
- **US8 (10)** depends on US1. Reconciliation is more useful after US2, but doesn't need it.
- **Polish (11)** comes last.

### Within each story

Tests first (watch them fail) → services → controllers and routes → inventory entries → module test run.

### Parallel opportunities

- Phase 1: T003–T005.
- Phase 2: T006–T008 together; T010–T012 beside T009; T013–T016 together after the migrations.
- US1 tests T019–T021 together.
- US2 tests T032–T037 together. T041, T042, T043 and T044 touch different files once T038–T040 are done.
- After US1, US4, US6, US7 and US8 touch mostly separate files and can be built by different people. They share `routes/api.php`, `routes/superadmin.php` and `tests/Inventory/entry_points.php`; merge those edits carefully.
- Docs T087–T091 in parallel.

### Parallel example: User Story 2

```text
T032 AiAdvisorCreditsTest   ‖ T033 WhatsAppCreditsExhaustedTest ‖ T034 OptionalAiRefusalTest
T035 KnowledgeCreditsTest   ‖ T036 ProactiveCreditsTest         ‖ T037 CreditsNeverBlockTest
then
T038 exception → T039 CreditBalances → T040 AiCostContext
then
T041 advisor ‖ T042 WhatsApp job ‖ T043 knowledge jobs ‖ T044 proactive job
```

---

## Implementation Strategy

### MVP (credits are a real limit)

1. Phases 1–2.
2. US1 (grants and debits) and US2 (refusal and guest fallback). Then stop and validate: a trial account spends credits, at 0 the advisor stops, guests are escalated, and reservations keep working.

### Incremental after the MVP

3. US3: expiry. Needed before the first period ends, one month after the first sale.
4. US4 and US5: visibility and warnings, so customers see the limit coming.
5. US6: top-ups, the way back from 0 before renewal.
6. US7 and US8: onboarding allowance, adjustments and reconciliation.
7. Polish, then SPEC-112 (gateway and billing suspension), which calls `confirmPaid()` and so grants top-ups unchanged.

## Notes

- `[P]` tasks touch different files and depend on no unfinished task.
- Never edit an invariant test only to make it pass; extend its dataset or list instead.
- If Postgres is not reachable, stop and say so.

## Requirements coverage (T095, 2026-12-02)

Every FR-001…FR-033 (with FR-014a, FR-024a, FR-024b) has a test in `tests/Feature/Billing/Credit*`, `OnboardingAllowanceTest`, `TopupPurchaseTest`, `OptionalAiRefusalTest`, `AiPlatform/AiAdvisorCreditsTest`, `Concierge/WhatsAppCreditsExhaustedTest`, `Knowledge/KnowledgeCreditsTest`, `Recommendations/ProactiveCreditsTest`, `Core/NotificationControllerTest`, `Superadmin/CreditAdministrationTest` or the invariants (`CreditsNeverBlockTest`, `CostVisibilityTest`, `EntryPointInventoryTest`, `SubscriptionRouteInventoryTest`, `BoundedListTest`). Partial points, by design (see plan, As built):

- FR-031: AI usage logs are reported as counts per capability, not matched one to one.
- FR-020: guarded by a code scan (only `AiCostContext` and `ProactiveGuardrails` read the balance) plus a sample of non-AI writes at a negative balance, rather than one request per module.
- SC-004 / SC-007 timing: the fixed reply is sent in the same job run, and the next AI action after a paid top-up succeeds; no wall-clock measurement.

Full run 2026-12-02: 3908 tests passed. T088-style manual walk on the dev database is left for the owner.
