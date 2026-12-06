---

description: "Task list for the payment gateway contract and billing suspension"
---

# Tasks: Payment Gateway Contract & Billing Suspension

**Input**: Design documents from `specs/036-payment-gateway-suspension/`

**Prerequisites**: [plan.md](plan.md), [spec.md](spec.md), [research.md](research.md), [data-model.md](data-model.md), [contracts/payments-api.md](contracts/payments-api.md), [contracts/superadmin-payments-api.md](contracts/superadmin-payments-api.md), [contracts/gateway-contract.md](contracts/gateway-contract.md), [quickstart.md](quickstart.md)

**Tests**: Included. `CLAUDE.md` and the constitution require them; [quickstart.md](quickstart.md) names what each must prove.

**Organization**: By user story, in the spec's priority order. Tables, models, enums, the gateway contract with its two drivers, and the payment record in `confirmPaid()` are foundational. Webhook intake is built in US1 (it is how an online payment arrives) and hardened in US6.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: Can run in parallel (different files, no dependency on an unfinished task)
- **[Story]**: The user story in [spec.md](spec.md) this task belongs to

## Rules for every task

- Billing tables are account-level (`hotel_group_id`): no `BelongsToHotel`. Tenant reads go through the caller's subscription (`App\Http\Controllers\Concerns\ResolvesSubscription::subscriptionOf($request, 'view'|'change')`); another account's ids are `404`.
- Every payment, by gateway, owner charge or super admin, goes through `App\Services\Billing\SubscriptionPayments::confirmPaid()`. Nothing else sets `orders.paid_at` or writes `payments`.
- Only `App\Services\Billing\BillingStanding` moves a subscription into or out of `grace` and `billing_suspended`, always inside `Subscriptions::locked()` and writing one `Subscriptions::audit()` event (`billing.<verb>`) with its trigger. `Subscription` stays unfillable (`forceFill()` only).
- Lock order: order row, then subscription row. Never the reverse.
- Provider-specific fields live only in a driver under `app/Services/Billing/Gateway/Drivers/`. Drivers never write to the database.
- Hotel-facing responses never carry `provider`, `provider_token`, `provider_session_id`, fees or `payload` (FR-028).
- `payments`, `payment_attempts` and `gateway_events` rows are never deleted. Amounts are integer minor units (`bigint`). Never floats.
- Every queued job: `$this->onQueue(QueueLane::DEFAULT->value)` in its constructor, `$timeout` under 360, listed in `tests/Inventory/entry_points.php` as cross-account with a reason.
- Owner write routes: `->middleware('not_impersonating')`. Pay and payment-method routes: `->withoutMiddleware('subscription_active')` and listed in `SubscriptionRouteInventoryTest`.
- Controllers stay thin and return `apiResponse()` with Resources.
- Feature tests: `uses(RefreshDatabase::class)`, API key in `beforeEach` (`putenv('API_KEY=test-api-key')` + `config(['app.api_key' => 'test-api-key'])`), records built with `Model::create([...])`, time moved with `$this->travelTo()`, `Notification::fake()` for notices, `config(['billing.gateway.driver' => 'fake'])` for online payments. Write each story's tests first and watch them fail.
- One test run at a time: `php artisan test tests/Feature/Billing --parallel --processes=4`; several modules serially; `composer test` where a task says so. Zero tests reported is a failure.
- Run `./vendor/bin/pint` before proposing a commit. Commit only when asked.

---

## Phase 1: Setup

**Purpose**: Branch, baseline, config, messages

- [X] T001 Create and switch to branch `036-payment-gateway-suspension` from `main`, carrying the untracked `specs/036-payment-gateway-suspension/` folder and `.specify/feature.json`
- [X] T002 Check `docker ps -a`: use `hospitality-postgres` if it is running; otherwise `docker compose -f .postgres/compose.yaml up -d`, never touching `pilot-postgres` or the shared volume. Run `composer test` to record a passing baseline, and report existing failures rather than fixing them
- [X] T003 [P] Add to `config/billing.php` ([R11](research.md#r11-configuration)): `payment_window_days` (`(int) env('BILLING_PAYMENT_WINDOW_DAYS', 7)`), `grace_days` (`(int) env('BILLING_GRACE_DAYS', 14)`), `grace_reminder_days` (`[7, 1]`), `billing_suspension_days` (`(int) env('BILLING_SUSPENSION_DAYS', 60)`), `suspension_expiry_reminder_days` (`[7]`), and `gateway` => [`driver` => `env('BILLING_GATEWAY_DRIVER', 'none')`, `return_url` => `env('BILLING_GATEWAY_RETURN_URL')`, `fake` => [`secret` => `env('BILLING_GATEWAY_FAKE_SECRET', 'fake-secret')`]]; add the keys, without values, to `.env.example`
- [X] T004 [P] Add to `lang/en/billing.php`: `online_payment_unavailable` ("Online payment is not available yet. Please contact support to pay this order."), `currency_not_supported`, `no_payment_method`, `payment_failed`, `payment_provider_unavailable`, `billing_suspended` ("Your account is read-only because an order is unpaid. Pay the overdue amount to restore it."), `overdue_orders` ("Pay or settle the overdue orders before choosing a plan."), `grace_not_active`, `grace_end_too_early`, and title/body pairs for `standing_grace_started`, `standing_grace_reminder`, `standing_suspended`, `standing_expiry_reminder`, `standing_expired`, `standing_restored`, `payment_failed_notice`, `payment_received_notice`

---

## Phase 2: Foundational

**Purpose**: Enums, tables, models, the gateway contract and drivers, and the payment record. **No story can start until this phase is done.**

### Enums

- [X] T005 [P] Create `app/Enums/PaymentMethodKind.php` (`gateway`, `bank_transfer`, `cash`, `cheque`, `other`) with `manualCases(): array` returning every case but `GATEWAY`
- [X] T006 [P] Create `app/Enums/PaymentAttemptTrigger.php` (`checkout`, `saved_method`, `automatic`) and `app/Enums/PaymentAttemptStatus.php` (`pending`, `succeeded`, `failed`, `abandoned`) with `isFinal(): bool` (true for every case but `PENDING`)
- [X] T007 [P] Create `app/Enums/GatewayEventType.php` (`payment_succeeded`, `payment_failed`, `checkout_expired`, `method_saved`, `method_removed`, `refunded`, `disputed`, `other`) and `app/Enums/GatewayEventStatus.php` (`received`, `processed`, `unmatched`, `mismatch`, `ignored`, `failed`)
- [X] T008 [P] Create `app/Enums/BillingNoticeKind.php` (`grace_started`, `grace_reminder`, `suspended`, `expiry_reminder`, `expired`, `restored`)
- [X] T009 [P] In `app/Enums/SubscriptionState.php`: `readOnly()` returns `[self::EXPIRED, self::BILLING_SUSPENDED]`; add `renews(): bool` (true for `ACTIVE` and `GRACE`); rewrite the class doc so it no longer says SPEC-112 is still to come

### Migrations (dated `2026_12_05`, never edit a shipped one)

- [X] T010 Create `database/migrations/2026_12_05_000001_add_billing_standing_to_subscriptions_and_orders.php` per [data-model.md](data-model.md): on `subscriptions` add `grace_started_at` (timestampTz null), `grace_ends_at` (timestampTz null, index), `billing_suspended_at` (timestampTz null), `billing_suspension_ends_at` (timestampTz null, index), `billing_notices_sent` (jsonb null); on `orders` add `due_at` (timestampTz null) and a partial index `(hotel_group_id, due_at) where paid_at is null` (raw `DB::statement`)
- [X] T011 Create `database/migrations/2026_12_05_000002_create_payment_tables.php` per [data-model.md](data-model.md): `payment_attempts` (partial unique `(order_id) where trigger = 'automatic'`), `payments` (`order_id` **unique**, `payment_attempt_id` fk null, `recorded_by` fk users null), `payment_methods` (partial unique `(hotel_group_id) where status = 'active'`, `provider_token` text), `gateway_events` (unique `(provider, provider_event_id)`, index `(status, received_at)`, `payload` jsonb, fks to account, order, attempt, payment all nullable); all `hotel_group_id` fks `restrictOnDelete()`; no soft deletes

### Models

- [X] T012 [P] Create `app/Models/Payment.php` (UUID, `Freezable` like `Order`, `Filterable`, casts `method` → `PaymentMethodKind`, `received_at` datetime, `amount_minor` integer; relations `order`, `attempt`, `recordedBy`; nothing writable after create)
- [X] T013 [P] Create `app/Models/PaymentAttempt.php` (UUID, `Filterable`, casts for `trigger`, `status`, `completed_at`; relations `order`, `payment`, `startedBy`)
- [X] T014 [P] Create `app/Models/PaymentMethod.php` (UUID, cast `provider_token` → `encrypted`, `$hidden = ['provider_token']`, `scopeActive()`, `description(): array` returning brand, last four, expiry)
- [X] T015 [P] Create `app/Models/GatewayEvent.php` (UUID, `Filterable`, casts `type`, `status`, `payload` array, `received_at`/`processed_at` datetime; relations `account`, `order`, `attempt`, `payment`)
- [X] T016 In `app/Models/Order.php`: add `due_at` to `$casts` and to `writableWhenFrozen()`; add `scopeOverdue(Builder $q, ?CarbonInterface $at = null)` (`due_at <= $at ?? now()`, `paid_at` null, and `whereNotExists` an adjustment with `voids_order_id` = this id); add `isOverdue(): bool`; relations `payment()` (hasOne) and `attempts()` (hasMany)
- [X] T017 In `app/Models/Subscription.php`: casts for the four new dates and `billing_notices_sent` (array); relation `paymentMethod()` (hasOne through `hotel_group_id`, active only); `hasOverdueOrders(): bool` and `overdueTotals(): array` (`[['currency', 'total_minor', 'orders']]`, grouped by currency) both reading `Order::overdue()`
- [X] T018 [P] Create `app/Support/Billing/AccountRecipients.php` with `for(string $accountId): Collection` (the owner and every admin of the account's hotels), moved from `CreditAlerts::recipients()`; make `app/Services/Billing/CreditAlerts.php` call it; run `php artisan test tests/Feature/Billing --parallel --processes=4` to prove the credit notices are unchanged

### Gateway contract and drivers ([contracts/gateway-contract.md](contracts/gateway-contract.md))

- [X] T019 [P] Create the value objects as readonly classes in `app/Services/Billing/Gateway/`: `CheckoutSession` (`url`, `providerSessionId`, `expiresAt`), `ChargeResult` (`status`, `providerReference`, `failureReason`, with `succeeded()`/`failed()`/`pending()` named constructors), `GatewayEventData` (fields per the contract), `PaymentDetails` (`method`, `provider`, `receivedAt`, `attempt`, `recordedBy`, `note`; `manual(PaymentMethodKind, CarbonInterface, User, ?string)` and `gateway(string $provider, PaymentAttempt, CarbonInterface)` constructors)
- [X] T020 [P] Create `app/Exceptions/Billing/OnlinePaymentUnavailable.php`, `GatewayUnavailable.php` and `InvalidGatewaySignature.php`; the first two extend `DomainRuleException` with `422 online_payment_unavailable` and `503 payment_provider_unavailable` (the `reason` in the body)
- [X] T021 Create `app/Contracts/Billing/PaymentGateway.php` with the eight methods of the contract
- [X] T022 [P] Create `app/Services/Billing/Gateway/Drivers/NullGateway.php`: `name()` `none`, `supportsCurrency()` false, every action throws `OnlinePaymentUnavailable`, `receiptUrl()` null
- [X] T023 [P] Create `app/Services/Billing/Gateway/Drivers/FakeGateway.php`: static outcome queue (`willSucceed()`, `willFail(string $reason)`, `willStayPending()`, `reset()`); `checkout()`/`setupMethod()` return `https://fake-gateway.test/...` urls; `charge()` pops the next outcome (default succeed) with reference `fake_ch_<attempt id>`; `parseWebhook()` verifies `X-Fake-Signature` = HMAC-SHA256 of the raw body with `billing.gateway.fake.secret` and throws `InvalidGatewaySignature` otherwise; static `event(GatewayEventType $type, array $fields): array` returns `[body, headers]` for tests; `receiptUrl()` returns `https://fake-gateway.test/receipts/<reference>`
- [X] T024 Create `app/Services/Billing/Gateway/PaymentGateways.php` extending `Illuminate\Support\Manager` (`getDefaultDriver()` from `billing.gateway.driver`; `createNoneDriver()`, `createFakeDriver()` which throws when `app()->isProduction()`); bind `PaymentGateway::class` to `app(PaymentGateways::class)->driver()` in `app/Providers/AppServiceProvider.php` with `bind()`, never `singleton()`, so a test that sets `billing.gateway.driver` after boot gets that driver (the manager reads the default on every call); reset `FakeGateway` in `tests/TestCase.php` `setUp()` alongside the `TenantContext` reset
- [X] T025 Write `tests/Feature/Billing/PaymentGatewayContractTest.php`: a dataset over both drivers proving the contract shape ([quickstart #21](quickstart.md)): `none` throws `OnlinePaymentUnavailable` for checkout, setup and charge; `fake` returns sessions and results; a fake event round-trips through `parseWebhook()`; a tampered body throws `InvalidGatewaySignature`; the `fake` driver is refused when the environment is `production`

### The payment record

- [X] T026 Extend `app/Services/Billing/SubscriptionPayments.php`: `confirmPaid(Order $order, string $reference, ?PaymentDetails $details = null)`; on the first confirmation create the `payments` row in the same transaction (`method` default `other`, `amount_minor`/`currency` = order total, `received_at` default now, `recorded_by` default `auth()->user()`), keeping every existing idempotency rule and the activation and top-up effects; `paid_at` stays `now()` ([R3](research.md#r3-one-confirmation-path-now-with-a-payment-record)); leave a marked hook where `BillingStanding::settle()` will be called (US3)
- [X] T027 Change `app/Http/Controllers/Superadmin/OrderController.php` `markPaid()` to pass `PaymentDetails::manual(PaymentMethodKind::OTHER, now(), $request->user(), null)`; extend `tests/Feature/Billing/PlanChoiceTest.php` (or the existing mark-paid test) to assert one `payments` row with method `other` and the super admin as `recorded_by`, and none on a repeat

**Checkpoint**: `php artisan migrate:fresh --seed` on the dev DB works; `php artisan test tests/Feature/Billing --parallel --processes=4` is green.

---

## Phase 3: User Story 1 - The owner pays an order online (Priority: P1) 🎯 MVP

**Goal**: The owner starts a payment for an unpaid order; the provider's success event pays it once and its effects follow.

**Independent Test**: With the fake driver, an owner of a trial account with a pending first order starts checkout, a `payment_succeeded` event arrives, and the subscription is `active` with its first period's credits; the same event again changes nothing.

### Tests for User Story 1

- [X] T028 [P] [US1] Write `tests/Feature/Billing/OrderCheckoutTest.php` ([quickstart #1, #5](quickstart.md)): checkout returns `201` with `checkout_url` and a `pending` attempt and changes no state; a fake `payment_succeeded` event activates the trial account and grants the period credits; a second checkout of the same order marks the first attempt `abandoned`; driver `none` → `422 online_payment_unavailable`; an unsupported currency → `422 currency_not_supported`; a paid order → `409`, a voided one `409`, another account's `404`; paying works while the account is `expired`; the owner gets one `PaymentReceivedNotification` (mail + database) for a gateway payment and one for a `mark-paid` record, and none on a repeated confirmation
- [X] T029 [P] [US1] Write `tests/Feature/Billing/PaymentAuthorizationTest.php` ([quickstart #6](quickstart.md)): a non-owner admin gets `403` on pay but `200` on `GET /subscription/payments` and `GET /subscription/orders`; an employee `403` on all three; an impersonation session is refused on pay; a super admin's own token is refused on the pay and payments routes (the payment-method routes are covered in T060)

### Implementation for User Story 1

- [X] T030 [US1] Create `app/Notifications/PaymentReceivedNotification.php` (queued on `default`, `afterCommit()`, mail + database, type `billing.payment_received`, data per [contracts/payments-api.md](contracts/payments-api.md)) and send it to the account owner from `SubscriptionPayments::confirmPaid()` after commit, only when a new `payments` row was written, whatever the method (gateway, owner charge or manual record, FR-024). Then create `app/Services/Billing/PaymentAttempts.php`: `startCheckout(Order, User): array{attempt, session}` (refuses paid/voided/adjustment orders with the existing `409`s, refuses unsupported currency, marks earlier `pending` checkout attempts of the order `abandoned`, creates the attempt, calls `checkout()` with `billing.gateway.return_url`, stores `provider_session_id`); `succeed(PaymentAttempt, string $providerReference, CarbonInterface $at)` (calls `confirmPaid($order, $reference, PaymentDetails::gateway(...))`, then marks the attempt `succeeded` — a final attempt never changes again, FR-015); `fail(PaymentAttempt, ?string $reason)` and `abandon(PaymentAttempt)` (no-ops on a final attempt)
- [X] T031 [P] [US1] Create `app/Http/Requests/Billing/PayOrderRequest.php` (`using`: `in:checkout,saved_method`, default `checkout`) and `app/Http/Controllers/Billing/OrderPaymentController.php` `store()`: `subscriptionOf($request, 'change')`, find the order within the subscription (`404` otherwise), `checkout` → `201` per [contracts/payments-api.md](contracts/payments-api.md); `saved_method` → `422 no_payment_method` until US5
- [X] T032 [US1] Create `app/Services/Billing/GatewayEvents.php` `apply(GatewayEvent)`: match the order and attempt from the event's references; `payment_succeeded` → `PaymentAttempts::succeed()`; `payment_failed` → `fail()`; `checkout_expired` → `abandon()`; set the event's `hotel_group_id`, `order_id`, `payment_attempt_id`, `payment_id`, `status = processed`, `processed_at`; anything else `ignored` (US5 and US6 add the rest)
- [X] T033 [US1] Create `app/Jobs/Billing/ProcessGatewayEventJob.php` (constructor takes the event id; `default` lane; `$tries = 3`, `$backoff = [30, 120]`, `$timeout = 120`): lock the event row, return unless `received`, call `GatewayEvents::apply()` inside a transaction; `failed()` sets status `failed` with the error and calls `PlatformAlerts`
- [X] T034 [US1] Create `app/Http/Controllers/Billing/GatewayWebhookController.php` per [R2](research.md#r2-webhook-intake): `404` unless `{provider}` equals the configured driver and it is not `none`; `parseWebhook()` (`InvalidGatewaySignature` → `400`, nothing stored, one `Log::warning` with the provider and IP only); `GatewayEvent::firstOrCreate(['provider', 'provider_event_id'], [... status received, received_at now, payload])`; dispatch `ProcessGatewayEventJob` with `afterCommit()` only when newly created; always `200` with no body echo
- [X] T035 [US1] Register routes in `routes/api.php`: `Route::post('/billing/webhooks/{provider}', GatewayWebhookController::class)->middleware('throttle:120,1')` beside the WhatsApp webhook, outside `api.key`, with a comment saying why; in the tenant group `POST /subscription/orders/{order}/pay` (`not_impersonating`, `withoutMiddleware('subscription_active')`) and `GET /subscription/payments`
- [X] T036 [P] [US1] Create `app/Http/Resources/Billing/PaymentResource.php` (id, order_id, order_kind, method, reference, amount_minor, currency, received_at, receipt_url from the gateway when `method` is `gateway`; nothing else) and `app/Http/Controllers/Billing/PaymentController.php` `index()` (`subscriptionOf($request, 'view')`, `GenericQuery::apply`, newest first)
- [X] T037 [US1] Extend `app/Http/Resources/Billing/OrderResource.php` with `due_at`, `overdue`, `payment` (`PaymentResource` or null) and `payment_in_progress`; allow `filter[overdue]` on `GET /subscription/orders` in `app/Http/Controllers/Billing/OrderController.php`; extend `app/Http/Resources/Billing/SubscriptionResource.php` with the `billing` block, `payment_method` (null until US5) and `online_payment_available` (driver is not `none`)
- [X] T038 [US1] Add `SubscriptionRouteInventoryTest` entries for the pay route; add the webhook route (`reason`: provider-signed, account-level, reads no hotel data) and `ProcessGatewayEventJob` (cross-account, reason) to `tests/Inventory/entry_points.php`; add `isolation` tests to `tests/Feature/Invariants/TenantIsolationTest.php`: another account's order is `404` on pay and its payments never appear
- [X] T039 [US1] Run `php artisan test tests/Feature/Billing --parallel --processes=4` until T025–T029 pass

**Checkpoint**: Orders can be paid online end to end with the fake driver.

---

## Phase 4: User Story 2 - An unpaid platform charge leads to grace, then billing suspension (Priority: P1)

**Goal**: Overdue platform orders put an `active` account in `grace`; still unpaid at grace end, it becomes `billing_suspended` (read-only, no AI, no renewal); after 60 days it expires.

**Independent Test**: Renew an active account whose renewal order stays unpaid; 7 days later it is `grace`; 14 days after that `billing_suspended`, a write gets `402 billing_suspended`, the advisor is refused, logins work.

### Tests for User Story 2

- [X] T040 [P] [US2] Write `tests/Feature/Billing/BillingStandingTest.php` ([quickstart #7, #9](quickstart.md)): `due_at` is set to created + 7 days for `period`, `upgrade`, `hotel_added` and positive `adjustment` orders of `active`, `grace` and `cancelled` subscriptions, and is null for `first_period`, `topup`, negative adjustments and trial orders; after the window `EnforceBillingStandingJob` moves the account to `grace` with `grace_ends_at` = `due_at` + 14 days and notifies the owner and every admin once; a second overdue order does not move `grace_ends_at`; reminders at 7 and 1 days are sent once each and a first run 20 hours before the end sends only the 1-day one; a `cancelled` subscription with an overdue order stays `cancelled`; a trial with an unpaid first order never enters `grace`; renewal keeps running in `grace`
- [X] T041 [P] [US2] Write `tests/Feature/Billing/BillingSuspensionTest.php` ([quickstart #10, #15](quickstart.md)): at `grace_ends_at` an account still overdue becomes `billing_suspended` with `billing_suspension_ends_at` = +60 days and a `suspended` notice; a write answers `402` with `reason: billing_suspended`; `GET` routes and login work; the advisor answers with the `billing_suspended` reason and `AiCostContext::for()` throws `SubscriptionInactiveException`; the manual `suspended_at`/`suspended_reason` columns stay null; no period renews while suspended; at 60 days it becomes `expired` with context `reason: billing` and an `expired` notice (and a reminder 7 days before); from that `expired` state `POST /subscription/plan` answers `409 overdue_orders` with the totals, and works once the orders are voided; a top-up is refused in `billing_suspended`
- [X] T042 [P] [US2] Extend `tests/Feature/Billing/TopupPurchaseTest.php` ([quickstart #18](quickstart.md)): a top-up can be bought in `grace`

### Implementation for User Story 2

- [X] T043 [US2] In `app/Services/Billing/Orders.php` `build()`: set `due_at = now() + billing.payment_window_days` for kinds `PERIOD`, `UPGRADE`, `HOTEL_ADDED`, and `ADJUSTMENT` with `net_minor > 0`, when the subscription state is `ACTIVE`, `GRACE` or `CANCELLED`; null otherwise ([R4](research.md#r4-when-an-order-is-overdue))
- [X] T044 [US2] Create `app/Services/Billing/BillingStanding.php` (constructor: `Subscriptions`): `enterGrace(Subscription, Order $order, string $trigger)` (only from `ACTIVE`; `grace_started_at = now`, `grace_ends_at = $order->due_at + billing.grace_days`; audit `grace_started` with `order_id`, `trigger`), `suspend(Subscription)` (only from `GRACE` with `hasOverdueOrders()`; dates per [data-model.md](data-model.md); audit `billing_suspended`), `expireSuspended(Subscription)` (calls `Subscriptions::expire()`, clears the four dates and notice keys, audit context `reason: billing`); each method a no-op when the state no longer matches under the lock; notices dispatched after commit through `AccountRecipients`
- [X] T045 [P] [US2] Create `app/Notifications/BillingStandingNotification.php` (queued on `default`, `afterCommit()`, `via` mail + database, `databaseType` `billing.<kind>`, `toArray` per [contracts/payments-api.md](contracts/payments-api.md); constructor `BillingNoticeKind $kind, string $accountId, array $facts`), modelled on `CreditThresholdNotification`
- [X] T046 [US2] Create `app/Jobs/Billing/EnforceBillingStandingJob.php` per [R6](research.md#r6-scheduler) (`default` lane, `$timeout = 300`, cross-account): (1) `ACTIVE` subscriptions `whereHas` an overdue order → `enterGrace()` with the oldest overdue order and trigger `overdue`; (2) grace reminders from `billing.grace_reminder_days`, closest due only, keyed `grace_<n>d` in `billing_notices_sent` under the lock (the `AdvanceSubscriptionsJob::remindTrials()` pattern); (3) `GRACE` past `grace_ends_at` → `suspend()`; (4) the expiry reminder (`expiry_<n>d`) and `expireSuspended()` past `billing_suspension_ends_at`; every query `lazyById()`; schedule it in `routes/console.php` `everyFifteenMinutes()->withoutOverlapping()` beside `AdvanceSubscriptionsJob`
- [X] T047 [US2] In `app/Services/Billing/Subscriptions.php` `renew()` loop on `$subscription->state->renews()` instead of `=== ACTIVE`; in `app/Jobs/Billing/AdvanceSubscriptionsJob.php` renew `whereIn('state', [ACTIVE, GRACE])`
- [X] T048 [US2] In `app/Http/Middleware/EnsureSubscriptionActive.php` answer `reason: billing_suspended` (message `billing.billing_suspended`) for that state and keep `subscription_inactive` for `expired`; in `app/Exceptions/SubscriptionInactiveException.php` make `reason()` return `billing_suspended` for that state (load the state in the constructor or pass it from `AiCostContext::for()`); check the advisor controller passes the reason through
- [X] T049 [US2] In `app/Http/Controllers/Billing/TopupController.php` allow `ACTIVE` and `GRACE`; in `app/Http/Controllers/Billing/SubscriptionController.php` `choose()` (or `PlanChanges`, wherever the state is checked) refuse from `EXPIRED` with `409`, `reason: overdue_orders` and `overdue` = `overdueTotals()` while `hasOverdueOrders()`
- [X] T050 [US2] Add `EnforceBillingStandingJob` to `tests/Inventory/entry_points.php` (cross-account, reason) and confirm `QueueLaneTest` and `JobTenantIsolationTest` pass; extend `tests/Feature/AiPlatform/AiAdvisorCreditsTest.php` (or the read-only advisor test) with the `billing_suspended` reason
- [X] T051 [US2] Run `php artisan test tests/Feature/Billing tests/Feature/AiPlatform` until T040–T042 pass and the existing read-only tests still pass

**Checkpoint**: Unpaid charges now have consequences.

---

## Phase 5: User Story 3 - Payment lifts a billing suspension automatically (Priority: P1)

**Goal**: When the last overdue order is paid or voided, `grace` or `billing_suspended` returns to `active` in the same transaction; the manual suspension is never touched.

**Independent Test**: Pay the only overdue order of a billing-suspended account; the next write succeeds and AI works. On an account that is also manually suspended, the billing state clears and the manual one stays.

### Tests for User Story 3

- [X] T052 [P] [US3] Write `tests/Feature/Billing/BillingRestoreTest.php` ([quickstart #11–#14](quickstart.md)): paying (fake gateway event, and `mark-paid`) the only overdue order of a `grace` and of a `billing_suspended` account returns `active` inside the same request, clears the four dates and `billing_notices_sent`, and sends `restored` once; with two overdue orders, paying one changes nothing; voiding the overdue order through `POST /superadmin/accounts/{account}/orders/adjustments` lifts too; a manually suspended and billing-suspended account, once paid, is `active` but still refused at login; the reverse: reactivating the manual suspension of a billing-suspended account (super-admin reactivate) leaves it `billing_suspended`, so login works and writes still answer `402 billing_suspended` (SC-005, both directions); suspended across a period end then paid → no renewal happened during suspension, a new period starts at the payment time with `period_anchor_at` = that time and its own order (with a `due_at`); paid before the period ended → the running period continues

### Implementation for User Story 3

- [X] T053 [US3] Add `settle(Subscription, string $trigger)` to `app/Services/Billing/BillingStanding.php`: under the lock, return unless `GRACE` or `BILLING_SUSPENDED` and `! hasOverdueOrders()`; set `ACTIVE` first (so the new period's order gets its `due_at` in `Orders::build()`), clear the dates and notice keys; then, when coming from `BILLING_SUSPENDED` and the current period's `ends_at <= now`, reset `period_anchor_at = now` and start a new period through a new public `Subscriptions::restartPeriod(Subscription, CarbonInterface)` (uses the private `startPeriod()` and dispatches `SubscriptionPeriodStarted` so credits are granted); audit `billing_restored` with the trigger; notice `restored` after commit
- [X] T054 [US3] Call `BillingStanding::settle($subscription, 'payment')` at the hook left in `SubscriptionPayments::confirmPaid()` (same transaction, after the order lock), and `settle($subscription, 'void')` at the end of `Orders::void()`'s transaction; make sure the lock order stays order → subscription
- [X] T055 [US3] Run `php artisan test tests/Feature/Billing --parallel --processes=4` until T052 passes

**Checkpoint**: P1 complete: pay online, grace, suspension and automatic lift.

---

## Phase 6: User Story 4 - A super admin records a payment by hand (Priority: P2)

**Goal**: Manual payments with method, reference and received date, through the same confirmation.

**Independent Test**: Record a bank transfer for a billing-suspended account's overdue order; it is `active`, and the payment shows the method, reference and super admin.

### Tests for User Story 4

- [X] T056 [P] [US4] Write `tests/Feature/Superadmin/ManualPaymentTest.php` ([quickstart #16](quickstart.md)): `POST /api/superadmin/orders/{order}/payments` records `bank_transfer` with reference, `received_at` and note, returns `201` with the order's `payment`, lifts a suspended account; the same reference again `200` and no second row; another reference on a paid order `409`; voided or adjustment order `409`; `method: gateway` and a future `received_at` are `422`; a hotel admin's token is refused; `GET /api/superadmin/accounts/{account}/payments` lists it with `recorded_by`

### Implementation for User Story 4

- [X] T057 [P] [US4] Create `app/Http/Requests/Superadmin/Billing/RecordPaymentRequest.php`: `method` required `in:` `PaymentMethodKind::manualCases()`; `reference` required string `max:255`; `received_at` required date `before_or_equal:today`; `note` nullable string `max:1000`
- [X] T058 [US4] Add `recordPayment()` to `app/Http/Controllers/Superadmin/OrderController.php` (calls `confirmPaid()` with `PaymentDetails::manual(...)`; `201` on a new payment, `200` when it already existed with that reference) and create `app/Http/Controllers/Superadmin/PaymentController.php` `index()` for an account's payments (super-admin `PaymentResource` variant including `recorded_by`, `provider`, `note`); register `POST /orders/{order}/payments` and `GET /accounts/{account}/payments` in `routes/superadmin.php`
- [X] T059 [US4] Run `php artisan test tests/Feature/Superadmin tests/Feature/Billing` until T056 passes

---

## Phase 7: User Story 5 - The owner saves a payment method for renewals (Priority: P2)

**Goal**: A saved method is charged once, automatically, for each new platform order; a failure starts grace and tells the owner to pay.

**Independent Test**: With the fake driver, save a method, renew: the renewal order is paid with no action. Make the fake decline: the account is `grace` at once, the owner is notified, and no second charge is ever tried.

### Tests for User Story 5

- [X] T060 [P] [US5] Write `tests/Feature/Billing/AutomaticChargeTest.php` ([quickstart #8](quickstart.md)): `POST /subscription/payment-method/setup` returns `201` with a url; a fake `method_saved` event stores the method (encrypted token, never in any response) and `GET /subscription` shows brand and last four; a second `method_saved` replaces the first; a renewal with a saved method is paid by `ChargeOrderJob` (attempt `automatic`, `succeeded`); a decline sets the attempt `failed`, `due_at` = failure time, the account `grace` at once and `PaymentFailedNotification` to the owner by mail and database with the `order_id`; dispatching the job again for the same order creates no second attempt; a top-up order is never charged automatically; `using: saved_method` on a top-up charges it, and its decline answers `422 payment_failed` without starting grace; `DELETE /subscription/payment-method` removes it and later orders are not charged; a provider error during the automatic charge counts as its one failed try; authorization for the two payment-method routes: a non-owner admin and an employee get `403`, an impersonation session is refused, a super admin's own token is refused, and both work while the account is `billing_suspended`

### Implementation for User Story 5

- [X] T061 [US5] Create `app/Jobs/Billing/ChargeOrderJob.php` (`default` lane, `$tries = 1`, `$timeout = 120`) and `PaymentAttempts::chargeAutomatically(Order)`: return if paid, voided or no active method; create the `automatic` attempt inside a transaction (catch the unique violation and return — the one-charge guarantee, FR-023a); call `charge()`; `succeeded` → `succeed()`; `pending` → leave for the webhook; `failed` or `GatewayUnavailable` → `fail()`, set `order.due_at = now()`, `BillingStanding::enterGrace($subscription, $order, 'charge_failed')`, notify the owner with `PaymentFailedNotification`. Known and accepted: if the worker dies between creating the attempt and calling `charge()`, the attempt stays `pending` and the order is never charged automatically; its 7-day `due_at` still starts grace, so do not relax the one-charge index to "fix" this
- [X] T062 [US5] In `Orders::build()`, after creating an order with a `due_at` for an account with an active `PaymentMethod`, dispatch `ChargeOrderJob` with `afterCommit()`; add `PaymentAttempts::chargeSavedMethod(Order, User)` for the owner's `using: saved_method` (separate `saved_method` attempt; failure → `422 payment_failed`, no grace) and wire it into `OrderPaymentController`
- [X] T063 [P] [US5] Create `app/Notifications/PaymentFailedNotification.php` (queued, `afterCommit()`, mail + database, type `billing.payment_failed`, data per the contract, with the `order_id` so the frontend links to its pay action); `PaymentReceivedNotification` already exists from T030
- [X] T064 [US5] Extend `GatewayEvents::apply()`: `method_saved` → in one transaction mark any active method of the account `removed` and create the new one from the event's method fields; `method_removed` → mark it `removed`
- [X] T065 [US5] Create `app/Http/Controllers/Billing/PaymentMethodController.php` (`setup()` → `setupMethod()` with the return url, `201`; `destroy()` → `detachMethod()` then mark `removed`, `404` when none) and `app/Http/Resources/Billing/PaymentMethodResource.php` (brand, last four, expiry only); register `POST /subscription/payment-method/setup` and `DELETE /subscription/payment-method` (`not_impersonating`, `withoutMiddleware('subscription_active')`); fill `payment_method` in `SubscriptionResource`; add both routes to `SubscriptionRouteInventoryTest` and `ChargeOrderJob` to `tests/Inventory/entry_points.php`
- [X] T066 [US5] Run `php artisan test tests/Feature/Billing --parallel --processes=4` until T060 passes

---

## Phase 8: User Story 6 - Webhook events are received safely and once (Priority: P2)

**Goal**: Verified, deduplicated, background-processed events that never pay twice or undo a payment; mismatches, unknown orders, refunds and disputes are recorded and alerted.

**Independent Test**: The same signed success event three times and one with a bad signature: one payment, one confirmation; the bad one refused, nothing stored.

### Tests for User Story 6

- [X] T067 [P] [US6] Write `tests/Feature/Billing/GatewayWebhookTest.php` ([quickstart #2–#4, #19](quickstart.md)): three identical events → one `gateway_events` row, one job dispatch, one payment; a dataset over every `GatewayEventType` (`payment_succeeded`, `payment_failed`, `checkout_expired`, `method_saved`, `method_removed`, `refunded`, `disputed`, `other`) sends each event twice and asserts one effect and one row (SC-002); `checkout_expired` marks a `pending` checkout attempt `abandoned`; `method_removed` marks the saved method `removed`; `other` is stored as `ignored`; a bad or missing signature → `400`, no row, one warning log; driver `none` or another provider name → `404`; `payment_failed` after `payment_succeeded` for the same attempt → order stays paid, event `processed`; amount or currency different from the order total → `mismatch`, order unpaid, platform alert; unknown order reference → `unmatched`, alert; `refunded` and `disputed` → linked to the payment, alert, order still paid, subscription state unchanged; a job that throws three times → `failed` and alert; the body is never echoed

### Implementation for User Story 6

- [X] T068 [US6] Extend `GatewayEvents::apply()`: before succeeding, compare the event amount and currency with the order total (`mismatch` + `PlatformAlerts` on difference, nothing paid); no matching order → `unmatched` + alert; `refunded`/`disputed` → set `payment_id` from the order's payment, `processed`, `PlatformAlerts` with account, order and type only (no payload), no state change ([R10](research.md#r10-refunds-and-disputes)); a failure event for a `succeeded` attempt → `processed` with no change
- [X] T069 [US6] Run `php artisan test tests/Feature/Billing --parallel --processes=4` until T067 passes

---

## Phase 9: User Story 7 - Super admins see and steer collection (Priority: P3)

**Goal**: Super admins see payments, attempts, events and standing dates, list overdue accounts, and extend grace.

**Independent Test**: Extend an account's grace by 7 days with a reason; it stays in grace past the original date and the event log shows who and why.

### Tests for User Story 7

- [X] T070 [P] [US7] Write `tests/Feature/Superadmin/BillingOverdueTest.php` ([quickstart #17](quickstart.md)): `POST /accounts/{account}/subscription/extend-grace` moves `grace_ends_at`, clears reminder keys after the new end, writes `billing.grace_extended` with the reason and the super admin as actor, and the job does not suspend at the old date; an earlier date or a non-grace account → `422`; `GET /billing/overdue` lists `grace` and `billing_suspended` accounts with totals per currency, `oldest_due_at`, dates and `manually_suspended`, filters by state and sorts; `GET /accounts/{account}/payment-attempts` and `/gateway-events` list the account's rows; `GET /gateway-events?filter[status]=unmatched` and `/gateway-events/{event}` (with payload) work; `AccountResource` shows billing dates and the manual `suspended_*` fields separately; a hotel admin's token is refused on all of them

### Implementation for User Story 7

- [X] T071 [US7] Add `extendGrace(Subscription, CarbonInterface $endsAt, string $reason)` to `BillingStanding` (only in `GRACE`; later than now and the current end; drop reminder keys for days now ahead; audit `grace_extended`) and `extendGrace()` with `app/Http/Requests/Superadmin/Billing/ExtendGraceRequest.php` (`ends_at` required date, `reason` required string `max:500`) in `app/Http/Controllers/Superadmin/AccountSubscriptionController.php`
- [X] T072 [P] [US7] Create `app/Http/Resources/Superadmin/PaymentAttemptResource.php` and `GatewayEventResource.php` (payload only on `show`), `app/Http/Controllers/Superadmin/GatewayEventController.php` (`index`, `show`, account-filtered `forAccount`) and add `attempts()` to `Superadmin/PaymentController.php`
- [X] T073 [P] [US7] Create `app/Http/Controllers/Superadmin/BillingOverdueController.php` returning a plain array per [contracts/superadmin-payments-api.md](contracts/superadmin-payments-api.md) (one grouped query over `Order::overdue()` joined to subscriptions and accounts; `filter[state]`, sort `oldest_due_at` default or `-total`)
- [X] T074 [US7] Extend `app/Http/Resources/Superadmin/AccountResource.php` and the super-admin subscription view with the billing dates, `payment_method` (with provider) and `online_payment_provider`; register the six routes in `routes/superadmin.php` with no group of their own
- [X] T075 [US7] Run `php artisan test tests/Feature/Superadmin tests/Feature/Billing` until T070 passes

---

## Phase 10: Polish & Cross-Cutting Concerns

- [X] T076 [P] Write `tests/Feature/Billing/PaymentVisibilityTest.php` ([quickstart #20](quickstart.md)): scan every hotel-facing billing response (subscription, orders, payments, pay, setup) for the keys `provider`, `provider_token`, `provider_session_id`, `payload`, `fee` and fail by name
- [X] T077 [P] Create `docs/payments-api-documentation.md` (pay, payments, payment method, webhook, notification types) and `docs/latest-changes-2026-12-05.md` (`402 reason: billing_suspended`, `409 overdue_orders`, top-ups in grace, new `billing`/`payment_method`/`online_payment_available` fields on the subscription, `due_at`/`overdue`/`payment`/`payment_in_progress` on orders, new notification types)
- [X] T078 [P] Update `docs/subscriptions-api-documentation.md` (grace and billing-suspension states, dates, the `billing` block), `docs/superadmin-billing-api-documentation.md` (manual payments, attempts, events, overdue list, extend grace, `mark-paid` now records a payment), `docs/superadmin-accounts-api-documentation.md` (billing vs manual suspension), `docs/credits-api-documentation.md` (top-ups in grace), `docs/staff-roles-api-documentation.md` (payments are admin-only, not a grantable permission)
- [X] T079 [P] Update `CLAUDE.md`: payments go only through `confirmPaid()`; `grace`/`billing_suspended` change only through `BillingStanding`; provider code only inside a gateway driver; the webhook route is outside `api.key` on purpose; `billing_suspended` is a read-only state
- [X] T080 [P] Seed for dev in `database/seeders/DatabaseSeeder.php`: nothing new by default; document `BILLING_GATEWAY_DRIVER=fake` for local walkthroughs in `docs/payments-api-documentation.md`
- [X] T081 Run `./vendor/bin/pint`, then `composer test` (full run with the invariants: `EntryPointInventoryTest`, `SubscriptionRouteInventoryTest`, `QueueLaneTest`, `JobTenantIsolationTest`, `CrossTenantRouteTest`, `SuperAdminDeniedOnTenantRoutesTest`, `CreditsNeverBlockTest`); fix failures inside billing and report any outside it
- [X] T082 Walk [quickstart.md](quickstart.md) and tick each scenario against its test; record any difference from the plan under an "As built" section in [plan.md](plan.md)

---

## Dependencies & Execution Order

### Phase dependencies

- **Setup (1)** → **Foundational (2)** → stories.
- **US1 (3)** needs Phase 2. It builds the webhook intake that US5 and US6 extend.
- **US2 (4)** needs Phase 2 only; it can run beside US1.
- **US3 (5)** needs US2 (`BillingStanding`) and the `confirmPaid()` hook from Phase 2. Its gateway-event test case needs US1.
- **US4 (6)** needs Phase 2; its "lifts suspension" case needs US3.
- **US5 (7)** needs US1 (attempts, events) and US2 (`enterGrace`).
- **US6 (8)** needs US1.
- **US7 (9)** needs US2 (grace dates) and US1 (attempts, events).
- **Polish (10)** after every story you deliver.

### Within each story

Tests first and failing → models/services → controllers and routes → inventories → module run.

### Parallel opportunities

- Phase 2: T005–T009 (enums), T012–T015 (models), T018, T019, T020, T022, T023 are separate files.
- US1 and US2 can be built side by side after Phase 2 (different services; they meet only in `confirmPaid()` in US3).
- Test-writing tasks within a story ([P]) run beside each other.
- US4 and US6 can run beside each other once US1 and US3 are done.
- Polish T076–T080 are separate files.

### Parallel example: User Story 2

```text
T040 BillingStandingTest.php      ┐
T041 BillingSuspensionTest.php    ├─ together
T042 TopupPurchaseTest.php        ┘
T045 BillingStandingNotification  ── beside T044 BillingStanding
```

---

## Implementation Strategy

### MVP (P1: money comes in, and non-payment has a consequence)

Phases 1–5: online payment with the fake driver, grace, billing suspension and the automatic
lift. Because the real driver is `none`, this also delivers grace and suspension for
manually-paid accounts in production: `mark-paid` records a payment and lifts.

### Incremental after the MVP

1. US4: proper manual payments (method, received date): what operations uses until a provider is chosen.
2. US6: webhook hardening (mismatch, unmatched, refunds, disputes).
3. US5: saved methods and the one automatic charge.
4. US7: super-admin views and grace extension.

## Notes

- `[P]` = different files, no dependency on an unfinished task.
- Never edit an invariant test only to make it pass; never edit a shipped migration.
- If Postgres is not reachable, stop and say so.

## Requirements coverage

| Requirement | Tasks |
| --- | --- |
| FR-001–FR-003 gateway contract, drivers, config | T019–T025 |
| FR-004–FR-008 payments, attempts, one confirmation, amount check, no partials | T011, T012, T013, T026, T030, T068 |
| FR-009–FR-011 owner surfaces, owner-only, paying in read-only states | T029, T031, T035–T037, T065 |
| FR-012–FR-016 webhooks | T033, T034, T067, T068 |
| FR-016a overdue | T016, T043, T061 |
| FR-017–FR-019a grace, suspension, pause, expiry | T044, T046–T049 |
| FR-020 lift | T053, T054 |
| FR-021 independent of manual suspension | T041, T052, T074 |
| FR-022 extend grace | T071 |
| FR-023 audit | T044, T053, T071 |
| FR-023a one automatic charge | T011, T061 |
| FR-024 notices | T030, T045, T046, T063 |
| FR-025 top-ups in grace | T042, T049 |
| FR-026 manual payment | T027, T057, T058 |
| FR-027 super-admin views | T072–T074 |
| FR-028 no provider data to hotels | T036, T065, T076 |
