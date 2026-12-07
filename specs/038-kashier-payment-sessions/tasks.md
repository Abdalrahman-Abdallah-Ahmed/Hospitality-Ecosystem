---

description: "Task list for Kashier payment sessions"
---

# Tasks: Kashier Payment Sessions

**Input**: Design documents from `specs/038-kashier-payment-sessions/`

**Prerequisites**: [plan.md](plan.md), [spec.md](spec.md), [research.md](research.md), [data-model.md](data-model.md), [contracts/gateway-contract.md](contracts/gateway-contract.md), [contracts/payments-api.md](contracts/payments-api.md), [quickstart.md](quickstart.md)

**Tests**: Included, because `CLAUDE.md` and the constitution require them. [quickstart.md](quickstart.md) says what each test must prove.

**Organization**: Tasks are grouped by user story, in the spec's priority order. The foundation comes first, because every story needs it:

- the `fetchResult()` contract method
- the shared event intake
- the attempt columns
- the Kashier config
- the bare Kashier driver with its config check

## Format: `[ID] [P?] [Story] Description`

- **[P]**: Can run in parallel: different files, and no dependency on an unfinished task.
- **[Story]**: The user story in [spec.md](spec.md) this task belongs to.

## Rules for every task

- **Kashier stays in its driver.** Everything Kashier-specific (URLs, field names, header names, the signature scheme, status words) lives only in `app/Services/Billing/Gateway/Drivers/KashierGateway.php` and `config/billing.php` → `gateway.kashier` (FR-001). Drivers never write to the database.
- **Keys stay in config.** Kashier keys are read only through `config('billing.gateway.kashier.*')` inside the driver. They never go into exceptions, log context, `gateway_events.payload`, resources, or `.env.example` values.
- **Only a verified result pays an order.** That means a verified webhook, or our own `fetchResult()` call. Nothing from the browser return URL is read except our own `attempt` parameter (FR-007).
- **Amounts are integer minor units.** Convert between minor units and Kashier's decimal strings with integer or string arithmetic. Never use floats.
- **Payments go through `confirmPaid()`.** Every payment ends in `PaymentAttempts::succeed()` and then `SubscriptionPayments::confirmPaid()`. Nothing else sets `orders.paid_at`.
- **Lock order:** order row, then attempt row, then subscription row.
- **Responses hide the provider.** Hotel-facing responses never carry the provider name, `provider_session_id`, transaction ids or `payload` (FR-018, spec 036 FR-028).
- **Queued jobs follow the house rules:**
  - `$this->onQueue(QueueLane::DEFAULT->value)` in the constructor
  - `$timeout` under 360
  - listed in `tests/Inventory/entry_points.php` as `cross_hotel` with a reason
  - listed in `tests/Feature/Invariants/JobSuspensionInventoryTest.php`
- **Controllers stay thin** and return `apiResponse()` with Resources.
- **Feature tests follow the house rules:**
  - `uses(RefreshDatabase::class)`
  - the API key in `beforeEach`: `putenv('API_KEY=test-api-key')` + `config(['app.api_key' => 'test-api-key'])`
  - records built with `Model::create([...])` or the existing `py*` helpers in `tests/Pest.php` (`pyActive`, `pyRenew`, `pyFake`, `pyWebhook`, `pyPaidEvent`)
  - `Http::fake()` with fixtures for Kashier, and `Http::preventStrayRequests()` in every Kashier test file
  - `$this->travelTo()` for time
  - each story's tests written first and watched failing
- **Test runs, one at a time:**
  - `php artisan test tests/Feature/Billing --parallel --processes=4`
  - for several modules, run them serially
  - run `composer test` where a task says so
  - zero tests reported is a failure
- **Before proposing a commit,** run `./vendor/bin/pint`. Commit only when asked.

---

## Phase 1: Setup

**Purpose**: Branch, baseline, config, fixtures

- [X] T001 Create and switch to branch `038-kashier-payment-sessions` from `main`, carrying the untracked `specs/038-kashier-payment-sessions/` folder and `.specify/feature.json`.
- [X] T002 (Baseline overlapped with in-progress edits and a billing run, so it was not clean; the final `composer test` is the reference.) Check `docker ps -a`. If `hospitality-postgres` is running, use it; otherwise run `docker compose -f .postgres/compose.yaml up -d`. Never touch `pilot-postgres` or the shared volume. Run `composer test` to record a passing baseline, and report existing failures rather than fixing them.
- [X] T003 [P] Add the Kashier settings to `config/billing.php` under `gateway` (research [R8](research.md#r8-configuration-and-availability-fr-016-fr-017)), next to `fake`. Add the `KASHIER_*` and `BILLING_GATEWAY_STATUS_CHECK_*` names to `.env.example`, without values.
  - **Kashier settings:** add `'kashier' => [...]` with:
    - `merchant_id` => `env('KASHIER_MERCHANT_ID')`
    - `secret_key` => `env('KASHIER_SECRET_KEY')`
    - `api_key` => `env('KASHIER_API_KEY')`
    - `mode` => `env('KASHIER_MODE', 'test')`
    - `session_minutes` => `(int) env('KASHIER_SESSION_MINUTES', 30)`
    - `allowed_methods` => `env('KASHIER_ALLOWED_METHODS', 'card,wallet')`
    - `max_failure_attempts` => `(int) env('KASHIER_MAX_FAILURE_ATTEMPTS', 3)`
  - **Provider-agnostic settings:** add, also under `gateway`:
    - `status_check_minutes` => `(int) env('BILLING_GATEWAY_STATUS_CHECK_MINUTES', 5)`
    - `status_check_hours` => `(int) env('BILLING_GATEWAY_STATUS_CHECK_HOURS', 24)`
- [X] T004 [P] Create `tests/Fixtures/Kashier/` with JSON fixtures built from the documented payloads (research R3, R5, R7), plus a `README.md` saying they are "documented shape, to be replaced by scrubbed test-mode captures (R11)":
  - `create-session.json` (with `_id` and `sessionUrl`)
  - `create-session-error.json`
  - `webhook-pay-success.json`
  - `webhook-pay-failure.json`
  - `webhook-pay-pending.json`
  - `webhook-refund-success.json`
  - `session-payment-success.json`
  - `session-payment-none.json`

---

## Phase 2: Foundational (blocking prerequisites)

**Purpose**: The contract change, the shared intake, the attempt columns, and a registered Kashier driver that reports availability. No user story starts before this phase ends.

- [X] T005 Write the migration `database/migrations/2026_12_06_000001_add_session_fields_to_payment_attempts.php`. It adds to `payment_attempts`:
  - `checkout_url` (`text`, nullable)
  - `expires_at` (`timestampTz`, nullable)
  - the index `(status, expires_at)`

  `down()` drops the index and the columns. Do not edit the spec 036 migration.
- [X] T006 Update `app/Models/PaymentAttempt.php`:
  - add `checkout_url` and `expires_at` to `$fillable`
  - cast `expires_at` as `datetime`
  - add `isOpen(): bool`. It returns true when `status === PENDING && checkout_url !== null && expires_at !== null && expires_at->gt(now()->addMinutes(2))` (data-model "Open-session rule").
- [X] T007 Add `fetchResult(PaymentAttempt $attempt): ?GatewayEventData` to `app/Contracts/Billing/PaymentGateway.php`. Its docblock says:
  - `null` means no final result yet
  - it returns the same `providerEventId` a webhook would give
  - it throws `GatewayUnavailable` on network or provider errors
  - it never throws for an unknown session

  Then implement it:
  - `app/Services/Billing/Gateway/Drivers/NullGateway.php` throws `OnlinePaymentUnavailable`.
  - `app/Services/Billing/Gateway/Drivers/FakeGateway.php` gets a static `willReport(GatewayEventType $type, array $fields)` that stores the next result, and `reset()` clears it. `fetchResult()` returns a `GatewayEventData` built like `parseWebhook()` from those fields, or `null`. Make it return the same `providerEventId` as `FakeGateway::event()` when the same `id` is passed.
- [X] T008 Extract the reference resolution and `firstOrCreate` from `app/Http/Controllers/Billing/GatewayWebhookController.php` into a new `app/Services/Billing/GatewayEventIntake.php`. The new method is `record(PaymentGateway $gateway, GatewayEventData $data): GatewayEvent`. The controller keeps:
  - the `404` guard
  - the signature `try`/`catch`
  - the early "already stored" acknowledgement
  - the `ProcessGatewayEventJob::dispatch(...)->afterCommit()` when `wasRecentlyCreated`

  This is a pure refactor: `tests/Feature/Billing/GatewayWebhookTest.php` must pass unchanged.
- [X] T009 Move the locked apply in `app/Jobs/Billing/ProcessGatewayEventJob.php::handle()` into a public `GatewayEvents::applyLocked(string $eventId): void` in `app/Services/Billing/GatewayEvents.php`. That method runs `DB::transaction`, takes `lockForUpdate`, skips the event unless it is `RECEIVED`, then calls `apply()`. The job calls it, and `PaymentAttempts::refresh()` (US2) reuses it. The job's `failed()` stays as it is.
- [X] T010 Create `app/Services/Billing/Gateway/Drivers/KashierGateway.php` implementing `PaymentGateway`:
  - `name()` returns `'kashier'`.
  - `available()` is true only when `merchant_id`, `secret_key` and `api_key` are non-empty and `mode` ∈ {`test`, `live`}. Otherwise it logs one `Log::warning('Kashier gateway is not configured.')` per process, naming the missing setting names but never their values, and returns false.
  - `supportsCurrency()` accepts `EGP`, `USD`, `GBP` and `EUR`.
  - a private `baseUrl()` returns `https://test-api.kashier.io` for `test` and `https://api.kashier.io` for `live`.
  - `receiptUrl()` returns `null`.
  - The other methods throw `LogicException('not implemented')` for now; they are filled in US1–US3.

  Register it in `app/Services/Billing/Gateway/PaymentGateways.php` as `createKashierDriver()`.
- [X] T011 Extend `tests/Feature/Billing/PaymentGatewayContractTest.php`:
  - `kashier` is picked by `config(['billing.gateway.driver' => 'kashier'])`.
  - With empty Kashier settings, `available()` is false and `POST /api/subscription/orders/{order}/pay` answers `422 online_payment_unavailable`.
  - `fetchResult()` on `none` throws `OnlinePaymentUnavailable`, and on `fake` returns `null` by default.
  - `supportsCurrency` on `kashier` is true for EGP/USD/GBP/EUR and false for `SAR`.

  Run `php artisan migrate` on the test DB through the normal test run, then `php artisan test tests/Feature/Billing --parallel --processes=4`.

**Checkpoint**: The contract is extended, the intake is shared, and Kashier is selectable. All spec 036 billing tests are green.

---

## Phase 3: User Story 1: The owner pays an order through Kashier (P1) 🎯 MVP

**Goal**: The owner gets a Kashier session for the exact order total. A signed Kashier success pays the order once. A second click while the session is open returns the same session.

**Independent test**: With Kashier faked over HTTP:

1. `/pay` answers `201` with a `payments.kashier.io` URL.
2. A signed `pay`/`SUCCESS` webhook makes the subscription `active`.
3. A second `/pay` before that answers `200 reused: true` with no HTTP call.

### Tests for User Story 1

- [X] T012 [P] [US1] Write `tests/Feature/Billing/KashierGatewayTest.php`, using `Http::fake` and `Http::preventStrayRequests`. It proves:
  - **The request.** `checkout()` sends `POST {base}/v3/payment/sessions` with:
    - headers `Authorization` = secret key and `api-key` = API key
    - `merchantId`, `order` = the attempt id
    - `amount` = `"3420.00"` for `total_minor` 342000
    - `currency`, `type` `"one-time"`, `paymentType` `"credit"`
    - `allowedMethods` `"card,wallet"`, `enable3DS` true, no `saveCard` (Kashier's firewall refuses it, 2026-12-07), `retrieveSavedCard` false, `manualCapture` false
    - `expireAt` = now + 30 min
    - `maxFailureAttempts` 3, `failureRedirect` true
    - `merchantRedirect` = `{return_url}?attempt={id}`
    - `serverWebhook` = the absolute `/api/billing/webhooks/kashier` URL
    - `customer.email` = the owner's email, `customer.reference` = the account id
    - `display` `"ar"` when `/pay` is sent `{"lang":"ar"}` or `Accept-Language: ar`, and `"en"` otherwise (including `lang` absent and `Accept-Language: fr`); an invalid `lang` gives `422`
  - **Amount conversion** is exact for 1, 99, 100 and 123456789 minor units.
  - **The session id** is read from `_id`, and from the `sessionUrl` path when `_id` is absent.
  - **Errors.** A non-2xx answer, or no `sessionUrl`, throws `GatewayUnavailable`.
  - **Mode.** Live mode uses `api.kashier.io`.
- [X] T013 [P] [US1] Update `tests/Feature/Billing/OrderCheckoutTest.php` (spec 036) for the open-session rule (FR-002a):
  - A second `/pay` while the attempt is open answers `200` with the same `attempt_id` and `checkout_url` and `reused: true`, and makes no driver call. Assert with a `FakeGateway` call counter, or `Http::assertSentCount` under kashier.
  - Within 2 minutes of `expires_at`, or after it, `/pay` opens a new attempt, and the older one stays `pending`. This replaces the old "abandons the previous attempt" expectation.
  - Two concurrent `/pay` calls give one attempt.
  - When the driver throws `GatewayUnavailable`, the answer is `503 payment_provider_unavailable` and the attempt is `failed` with `failure_reason` `provider_unavailable`.
- [X] T014 [P] [US1] Write the happy-path cases of `tests/Feature/Billing/KashierWebhookTest.php`:
  - A signed `webhook-pay-success.json`, with `merchantOrderId` = the attempt id, `amount` equal to the order total and the right currency, posted to `/api/billing/webhooks/kashier` with a correct `x-kashier-signature`, answers `200`. After the job runs, the order is paid with `payments.reference` = `transactionId`, `provider` = `kashier`, and the trial subscription is `active`.
  - The same body posted 3 times gives one payment and one `gateway_events` row, keyed `pay:{transactionId}:SUCCESS`.
  - The owner of another account's order, an admin who is not the owner, and an impersonation session are refused on `/pay` exactly as in spec 036.
  - Add a `kashierSign(array $data): string` helper in the file, computed the documented way (research R5), and a `kashierWebhook(array $data)` poster.

### Implementation for User Story 1

- [X] T015 [US1] Implement `KashierGateway::checkout()` in `app/Services/Billing/Gateway/Drivers/KashierGateway.php`:
  - Build the body exactly as research [R3](research.md#r3-creating-the-session). `merchantRedirect` appends `attempt={id}` to `config('billing.gateway.return_url')`, keeping any existing query. `serverWebhook` is `url('/api/billing/webhooks/kashier')`. `display` comes from `app()->getLocale()` (`ar` → `"ar"`, else `"en"`), which `OrderPaymentController` sets (T017). `description` is the order kind and short id, with no personal data. The owner's email comes from `$attempt->startedBy?->email`, otherwise the account owner's email.
  - Convert the amount with integer division and modulo into `"{major}.{minor:02d}"`.
  - Send with `Http::timeout(10)->withHeaders([...])->post(...)` and no retry.
  - If the response is not 2xx, or `sessionUrl` is missing, throw `GatewayUnavailable`. Log the status code and Kashier's error message, never the request headers.
  - Return `CheckoutSession(url: sessionUrl, providerSessionId: _id ?? the last path segment of sessionUrl, expiresAt: the expireAt sent)`.
- [X] T016 [US1] Change `startCheckout()` in `app/Services/Billing/PaymentAttempts.php`:
  1. Inside the existing order-locked transaction, after `assertPayable()`, look for a `pending` attempt of the order. If one exists and `isOpen()`, return `['attempt' => $it, 'session' => new CheckoutSession($it->checkout_url, $it->provider_session_id, $it->expires_at), 'reused' => true]`.
  2. Remove the `update(['status' => ABANDONED ...])` of other pending attempts.
  3. Otherwise create the attempt. Outside the transaction, call `gateway->checkout()`. On `GatewayUnavailable`, call `$this->fail($attempt, 'provider_unavailable')` and rethrow.
  4. Then save `provider_session_id`, `checkout_url` and `expires_at` on the attempt, and return `reused => false`.

  Update the docblock to match.
- [X] T017 [US1] Update `app/Http/Resources/Billing/PaymentStartResource.php` to add `'reused' => (bool) ($this->resource['reused'] ?? false)`. In `app/Http/Controllers/Billing/OrderPaymentController.php`, validate an optional `lang` (`in:ar,en`) and call `app()->setLocale($request->input('lang') ?? $request->getPreferredLanguage(['en', 'ar']) ?? 'en')` before starting the checkout; answer `200` with message `Checkout in progress.` when `reused`, and `201` `Checkout started.` otherwise.
- [X] T018 [US1] Implement `KashierGateway::parseWebhook()` for the payment path:
  - **Read the body.** Read the JSON body. If `event` or `data` is missing, or `data.signatureKeys` is not a non-empty array, throw `InvalidGatewaySignature`.
  - **Check the signature.**
    1. Sort the `signatureKeys`.
    2. Build `implode('&', key.'='.rawurlencode((string) data[key]))`. Confirm `urlencode` vs `rawurlencode` against the documented example string in research R5, and use whichever reproduces it.
    3. Compute `hash_hmac('sha256', ..., api_key)`.
    4. Compare with `hash_equals` against `strtolower(header('x-kashier-signature'))`.
    5. Throw `InvalidGatewaySignature` if the header is missing or the digest differs.
  - **Require the key fields.** Throw `InvalidGatewaySignature` if any of `status`, `amount`, `currency` or `merchantOrderId` is not in `signatureKeys` (FR-012).
  - **Return a `GatewayEventData`** with:
    - `providerEventId` = `"{event}:{transactionId}:{status}"`
    - `type` per the R5 table
    - `attemptId` = `merchantOrderId`, `orderId` = null
    - `amountMinor` = the decimal `amount` converted by string arithmetic (split on `.`, pad to 2 digits; reject more than 2 decimals by returning `amountMinor` null, which becomes a mismatch)
    - `currency`, and `providerReference` = `transactionId`
    - `failureReason` = trim(`transactionResponseCode` + ' ' + `transactionResponseMessage.en`), or null (one text column; the owner-facing text is localized in T024)
    - `payload` = `data` with `card` replaced by `['cardBrand' => ..., 'maskedCard' => ...]` and `signatureKeys` kept

**Checkpoint**: US1 tests and spec 036's billing tests are green. An owner can pay through Kashier, and the open session is reused.

---

## Phase 4: User Story 2: The owner sees the result after paying (P1)

**Goal**: The return screen reads one route that shows `pending`, `succeeded` or `failed`. Reading a pending attempt asks Kashier directly, so a success shows within seconds even without a webhook.

**Independent test**:

1. Leave a Kashier attempt pending with no webhook. `GET /api/subscription/payment-attempts/{id}` with the `session-payment-success.json` fixture answers `succeeded` and the order is paid.
2. A webhook for the same transaction afterwards changes nothing.
3. An altered return URL pays nothing.

### Tests for User Story 2

- [X] T019 [P] [US2] Write `tests/Feature/Billing/PaymentAttemptStatusTest.php`:
  - **Owner and admin reads.** The owner and another admin of the account get `200` with `attempt_id`, `order_id`, `status`, `failure_reason`, `order_paid`, `checkout_url` and `expires_at`. The last two are non-null only while the attempt is open.
  - **Refusals.** An employee gets `403`. Another account's attempt id gives `404`, and so does a random UUID. An impersonation session may read.
  - **Refresh.** A pending attempt, with `FakeGateway::willReport(PAYMENT_SUCCEEDED, [... matching amount])`, is `succeeded` in the same response, and the subscription is `active`. A webhook for the same event afterwards is acknowledged and creates no second payment or event row.
  - **Throttle.** Two reads within 10 s call `fetchResult` once.
  - **Provider down.** `GatewayUnavailable` during the refresh still answers `200` with `pending`.
  - **Failure and read-only state.** A failed attempt shows its `failure_reason`. The response contains no `provider`, `provider_session_id` or `payload`. The route works for a `billing_suspended` account.
- [X] T020 [P] [US2] Add the status-check cases to `tests/Feature/Billing/KashierGatewayTest.php`:
  - `fetchResult()` calls `GET {base}/v3/payment/sessions/{provider_session_id}/payment` with the `Authorization` header.
  - `session-payment-success.json` maps to `PAYMENT_SUCCEEDED` with the same `providerEventId` as the matching webhook fixture.
  - `session-payment-none.json` maps to `null`.
  - A 404 maps to `null`.
  - A 5xx or timeout throws `GatewayUnavailable`.
- [X] T021 [P] [US2] Add a test to `PaymentAttemptStatusTest.php`: with no Kashier result (`session-payment-none.json`, or `FakeGateway` reporting `null`), `GET /api/subscription/payment-attempts/{id}?paymentStatus=SUCCESS&transactionId=TX-1&signature=<any>` answers `pending` and the order stays unpaid with no `payments` row.

### Implementation for User Story 2

- [X] T022 [US2] Implement `KashierGateway::fetchResult()`:
  - Call `Http::timeout(10)->withHeaders(['Authorization' => secret_key])->get("{base}/v3/payment/sessions/{$attempt->provider_session_id}/payment")`.
  - Return `null` when `provider_session_id` is null, on a 404, or when there is no final transaction.
  - Throw `GatewayUnavailable` on 5xx or connection errors.
  - Map a found transaction through the same private `toEventData(string $event, array $data)` used by `parseWebhook()`. With no `event` in the answer, use `pay`, so `providerEventId` matches the webhook's `pay:{transactionId}:{status}`.
  - Keep the response parsing in one private method with a `// R11: confirm against a test-mode capture` comment.
- [X] T023 [US2] Add `refresh(PaymentAttempt $attempt): PaymentAttempt` to `app/Services/Billing/PaymentAttempts.php`:
  1. Return the attempt as it is if it is final.
  2. Call `$this->gateway->fetchResult($attempt)`. If it returns `null`, return the attempt.
  3. Otherwise call `app(GatewayEventIntake::class)->record($this->gateway, $data)`. If the event was newly created, call `app(GatewayEvents::class)->applyLocked($event->id)` inline.
  4. Return `$attempt->fresh()`.

  Let `GatewayUnavailable` propagate to the caller.
- [X] T024 [US2] Create `app/Http/Resources/Billing/PaymentAttemptStatusResource.php` with the fields from [contracts/payments-api.md](contracts/payments-api.md):
  - `order_paid` = `$attempt->order->paid_at !== null`
  - `failure_reason`: for a `failed` attempt, `__('billing.payment_attempt_failed')` (or `__('billing.payment_provider_unavailable')` when the stored reason is `provider_unavailable`), followed by the stored provider text in parentheses when there is one; add `payment_attempt_failed` to `lang/en/billing.php` (only: `lang/ar/billing.php` keeps staff billing messages English until a staff locale exists, spec 035 R7)
  - `checkout_url` and `expires_at` only when `isOpen()`, else `null`
  - no provider fields
- [X] T025 [US2] Create `app/Http/Controllers/Billing/PaymentAttemptController.php` with `show(Request $request, string $attempt, PaymentAttempts $attempts)`:
  1. `$subscription = $this->subscriptionOf($request, 'view')`, using `ResolvesSubscription`.
  2. Find the attempt with `order.subscription_id = $subscription->id`, or give `404`.
  3. If it is pending, use `Cache::lock("payment-attempt-refresh:{$id}", 10)->get(fn () => ...)` to call `$attempts->refresh()`, catching `GatewayUnavailable` (log a warning with the attempt id only).
  4. Return `apiResponse('Payment attempt.', 200, PaymentAttemptStatusResource::make(...))`.

  Register `Route::get('/subscription/payment-attempts/{attempt}', [PaymentAttemptController::class, 'show'])` next to the payments routes in `routes/api.php`.
- [X] T026 [US2] Add `'GET api/subscription/payment-attempts/{attempt}' => ['covered_by' => 'keeps one account out of another account attempts (spec 038)']` to the route list in `tests/Inventory/entry_points.php`, next to `GET api/subscription/orders/{order}`, then run `php artisan test tests/Feature/Invariants --filter="EntryPoint|CrossTenant|SuperAdminDenied"`.

**Checkpoint**: US1 and US2 are green. The return screen has everything it needs.

---

## Phase 5: User Story 3: Kashier's notifications are verified and processed once (P1)

**Goal**: Only signed notifications are accepted. Each transaction event is processed once, whether it arrives per session, from the dashboard, or after a status check. Failures, pending payments, refunds and mismatches each do the right thing.

**Independent test**: Post one signed success 3 times and one with a bad signature. The result is one payment, one event row, and a `400` plus a log line for the bad one.

### Tests for User Story 3

- [X] T027 [P] [US3] Add the hardening cases to `tests/Feature/Billing/KashierWebhookTest.php`:
  - **Bad signatures are refused.** A missing header, a wrong digest, and a body edited after signing each give `400`, no `gateway_events` row, and one `Log::warning` (`Log::spy()`).
  - **Unsigned key fields are refused.** `signatureKeys` without `amount` gives `400`, and so does one without `merchantOrderId`.
  - **Signature case.** An upper-case hex signature is accepted.
  - **Failure.** `pay`/`FAILURE` marks the attempt `failed` with `failure_reason` from the code and message, and the order stays unpaid. `reject`/`FAILURE` does the same.
  - **Pending.** `pay`/`PENDING` gives an `ignored` event, and the attempt stays `pending`.
  - **Mismatch.** An amount one minor unit off, or another currency, gives a `mismatch` event and a platform alert, and the order stays unpaid.
  - **Refunds.** `refund`/`SUCCESS`, `partial_refund`, `void` and `reversal` for a paid order give a `refunded` type, a `processed` event linked to the payment, and an alert, and the order and subscription are unchanged.
  - **Unmatched.** An unknown `merchantOrderId` gives an `unmatched` event.
  - **Late success.** A success for an attempt already `abandoned` still pays the order.
  - **Duplicate payment.** A success for an attempt whose order was paid by another attempt is kept with `failure_reason` `duplicate_payment` and alerted.
  - **Dedupe.** The same `pay:{tx}:SUCCESS` delivered after a refresh already stored it is acknowledged and not processed again (FR-014a).

### Implementation for User Story 3

- [X] T028 [US3] Complete the `event`/`status` mapping in `KashierGateway` per the research [R5](research.md#r5-webhook-verification-and-mapping) table:
  - `pay` or `capture` with `SUCCESS` → `PAYMENT_SUCCEEDED`
  - `pay`, `capture` or `reject` with `FAILURE` → `PAYMENT_FAILED`
  - `refund`, `partial_refund`, `void` or `reversal` with `SUCCESS` → `REFUNDED`
  - `PENDING` → `OTHER`
  - anything else → `OTHER`

  Keep the original `event` in `payload` so the refund alert names it. Make sure `GatewayEvents::refundOrDispute()` resolves the payment from `order_id`. If an event carries only an attempt reference, the intake already resolves `order_id` from the attempt; confirm this in the test.
- [X] T029 [US3] Run the Kashier tests and spec 036's `GatewayWebhookTest`. If the existing `apiResponse('Received.', 200)` needs no change, leave it. Record in `tests/Fixtures/Kashier/README.md` that the empty-body question (R11-5) is still open for the test-mode check.

**Checkpoint**: The P1 stories are complete. This is the MVP: Kashier collects money safely, and the owner sees the result.

---

## Phase 6: User Story 4: Operators switch between test and live Kashier (P2)

**Goal**: Mode and keys are configuration. Incomplete settings disable online payment cleanly, and a notification from the other mode never verifies.

**Independent test**: With the API key missing, `/pay` answers `422 online_payment_unavailable` and one warning is logged. With full test settings, `/pay` works.

### Tests for User Story 4

- [X] T030 [P] [US4] Write the mode and config cases in `tests/Feature/Billing/KashierGatewayTest.php`:
  - Each missing setting (`merchant_id`, `secret_key`, `api_key`), and `mode = 'staging'`, gives `available()` false. `/pay` answers `422 online_payment_unavailable`, the webhook route answers `404`, and the log names the missing setting but not any value.
  - A webhook signed with a different `api_key` (the other mode's key) is refused with `400`.
  - The test-mode and live-mode hosts are chosen by `mode`.
- [X] T031 [P] [US4] Write `tests/Feature/Billing/KashierSecretsTest.php` (SC-006). Set distinctive key values. Then run a checkout, a webhook, a refused webhook, a status read and a mismatch. Assert that no key value appears in:
  - any `gateway_events.payload`
  - any `payment_attempts` column
  - any JSON response
  - the log (`Log::spy()` / a test log channel)

### Implementation for User Story 4

- [X] T032 [US4] Harden `KashierGateway::available()` and the HTTP calls for anything T030/T031 reveal. Typical needs: one memoized warning per instance, and exception messages built without headers.

**Checkpoint**: Environments can be configured and switched safely.

---

## Phase 7: User Story 5: Super admins can follow a Kashier payment (P3)

**Goal**: Spec 036's super-admin attempt and event views show the Kashier references, and hotel users never see them.

**Independent test**: After a Kashier test payment, the super-admin account view lists the attempt with its session reference, status and failure reason, plus the stored notification.

### Tests for User Story 5

- [X] T033 [P] [US5] Add cases to the existing super-admin payment tests in `tests/Feature/Superadmin/`. Find the file covering `PaymentAttemptResource` / `GatewayEventResource` with `Grep`. The cases:
  - The attempt shows `provider` `kashier`, `provider_session_id`, `expires_at`, status and `failure_reason`.
  - The event shows `provider_event_id` `pay:{tx}:SUCCESS` and the scrubbed payload, with card brand and masked number only.
  - The tenant `GET /api/subscription/payments` and `payment-attempts/{id}` show none of these.

### Implementation for User Story 5

- [X] T034 [US5] Add `expires_at` and `checkout_url` to `app/Http/Resources/Superadmin/PaymentAttemptResource.php` if they are missing, and nothing else. `GatewayEventResource` already shows the payload to super admins.

---

## Phase 8: Cross-cutting: the five-minute status check (supports US1–US3, FR-009/FR-010)

**Purpose**: Settle attempts whose owner never came back and whose webhook never arrived, and abandon the stale ones.

- [X] T035 [P] Write `tests/Feature/Billing/RefreshPendingPaymentAttemptsJobTest.php`:
  - **Checked attempts.** Pending gateway attempts with `expires_at + 24h > now` are refreshed. With `FakeGateway::willReport(success)` the order is paid.
  - **Abandoned attempts.** Attempts past that window become `abandoned` without a provider call. A later signed success still pays the order.
  - **Ignored attempts.** Attempts with a null `expires_at` older than 24 h after `created_at` are abandoned. Final attempts are untouched.
  - **Isolation.** A `GatewayUnavailable` on one attempt doesn't stop the others.
  - **Lane.** The job is on the `default` lane.
- [X] T036 Create `app/Jobs/Billing/RefreshPendingPaymentAttemptsJob.php`:
  - `onQueue(QueueLane::DEFAULT->value)`, `$timeout = 300`, `$tries = 1`.
  - `handle(PaymentAttempts $attempts)` first abandons pending attempts where `coalesce(expires_at, created_at) + status_check_hours < now()`, through a new `PaymentAttempts::abandonExpired(): int`.
  - It then chunks the remaining pending attempts by id, 50 at a time, and calls `refresh()` on each inside `try`/`catch (GatewayUnavailable|OnlinePaymentUnavailable)`, logging the attempt id.
  - It runs outside any hotel tenant context, as `ProcessGatewayEventJob` does.

  Add `abandonExpired()` to `app/Services/Billing/PaymentAttempts.php`. It uses `close()` per attempt, so `isFinal()` is respected.
- [X] T037 Schedule it in `routes/console.php` next to `EnforceBillingStandingJob`: `Schedule::job(new RefreshPendingPaymentAttemptsJob)->everyFiveMinutes()->withoutOverlapping();`, with a comment that the cadence is `billing.gateway.status_check_minutes` (5). Always scheduled: at the top of `handle()`, return early when `app(PaymentGateway::class)->available()` is false, before abandoning anything.
- [X] T038 Add the job to `tests/Inventory/entry_points.php` as `'App\\Jobs\\Billing\\RefreshPendingPaymentAttemptsJob' => ['scope' => 'cross_hotel', 'reason' => 'Account-level payments: settles pending gateway attempts with the provider (spec 038)']`. Also add it to the scheduled list there if `EnforceBillingStandingJob` appears in one, and to `tests/Feature/Invariants/JobSuspensionInventoryTest.php` with the reason "a payment must be recorded even for a suspended account (spec 038)".

---

## Phase 9: Polish and cross-cutting concerns

- [X] T039 [P] Update `docs/payments-api-documentation.md`:
  - the `/pay` `200 reused` answer and the `503`
  - the new `GET /api/subscription/payment-attempts/{attempt}`, with its body and errors
  - the return step: full-page redirect, the `?attempt=` parameter, polling every 3 s for up to 60 s, and the three end screens
  - the Kashier webhook
  - an **Operator setup** section listing the env names, the dashboard webhook per mode, its events, and the test cards from research R11
- [X] T040 [P] Append to `docs/latest-changes-2026-12-06.md`, or create the dated file for the merge day:
  - `/pay` now reuses an open session (`200`, `reused: true`) instead of replacing it
  - the new attempt status route
  - Kashier as a provider
  - the frontend's return route and polling
- [X] T041 [P] (No env list exists under `deploy/`; the operator setup lives in `docs/payments-api-documentation.md`.) Add the Kashier settings and the dashboard-webhook step to the deploy notes in `deploy/` (the env list or README the deploy uses; find it with `Grep` for `BILLING_GATEWAY_DRIVER`).
- [ ] T041a [P] After merge, hand the frontend changes over with the `/frontend-apply-changes` skill (FR-019): the `lang` on `/pay`, the full-page redirect, the return route with `?attempt=`, and polling `payment-attempts/{id}`.
- [X] T042 Run the `/simplify` skill on the changed code, and apply its fixes.
- [X] T043 Run `./vendor/bin/pint`, then `php artisan test tests/Feature/Billing --parallel --processes=4`, then `php artisan test tests/Feature/Superadmin`, then `composer test`. Fix failures inside billing, and report any outside it.
- [ ] T044 Do the manual test-mode walkthrough in [quickstart.md](quickstart.md), steps 1–7, with real Kashier test keys, if the user provides them. Replace the fixtures in `tests/Fixtures/Kashier/` with the scrubbed captures (step 8), adjust the two parsing methods if R11 differs, rerun T043, and tick R11 in [research.md](research.md). If keys are not available, report R11 as open.

---

## Dependencies and execution order

### Phase dependencies

- **Setup (T001–T004)** comes first. T003 and T004 can run in parallel.
- **Foundational (T005–T011)** blocks every story:
  - T005 before T006.
  - T007, T008 and T009 can run in any order after T006.
  - T010 after T003.
  - T011 last.
- **US1 (T012–T018)** comes after the foundation.
- **US2 (T019–T026)** needs T015/T016 (a real attempt with a session id) and T009.
- **US3 (T027–T029)** needs T018.
- **US4 (T030–T032)** needs T010; it can run after the foundation, in parallel with US1–US3.
- **US5 (T033–T034)** needs T016 (the new attempt columns filled).
- **The status job (T035–T038)** needs T023 (`refresh()`).
- **Polish (T039–T044)** comes last.

### Within each story

The tests come first and must fail. Then the driver, then the service, then the controller and route, then the inventory.

### Parallel opportunities

- T003 ‖ T004.
- T012 ‖ T013 ‖ T014 (three test files).
- T019 ‖ T020 ‖ T021.
- T030 ‖ T031.
- T039 ‖ T040 ‖ T041.
- US4 can run in parallel with US1–US3 once the foundation is done.

### Parallel example: User Story 1

```text
Together:  T012 KashierGatewayTest (session request)
           T013 OrderCheckoutTest (open-session reuse)
           T014 KashierWebhookTest (happy path)
Then:      T015 checkout() → T016 startCheckout() → T017 resource/controller → T018 parseWebhook()
```

## Implementation strategy

### MVP (P1: Kashier collects money and the owner sees it)

Phases 1–5, plus the status job (Phase 8):

- an owner pays through Kashier
- a second click reuses the session
- signed webhooks pay once
- the return screen shows the result
- the five-minute check settles anything a webhook missed

### Incremental after the MVP

1. US4: hardening for configuration, modes and secrets. Needed before setting live keys.
2. US5: super-admin visibility of the Kashier references.
3. Polish: docs, simplify, the full run, and the test-mode walkthrough that closes R11.

## Notes

- Never edit an invariant test only to make it pass, and never edit a shipped migration.
- If Postgres is not reachable, stop and say so.
- No test may call Kashier for real. Use `Http::preventStrayRequests()` in every Kashier test file.

## Requirements coverage

| Requirement | Tasks |
| --- | --- |
| FR-001 Kashier behind the contract | T007, T010, T015, T018, T022 |
| FR-002 session fields, page language | T012, T015, T017 |
| FR-002a one open session per order | T006, T013, T016, T017 |
| FR-003 one-time, no saved card | T012, T015 |
| FR-004 currencies | T010, T011 |
| FR-005, FR-006 page address, full-page redirect | T017, T039 |
| FR-007 only verified results pay | T021, T022, T023 |
| FR-008 attempt status for the owner | T019, T024, T025 |
| FR-009 status check on read and every 5 min | T019, T020, T022, T023, T025, T035–T037 |
| FR-010 abandon after 24 h | T035, T036 |
| FR-011, FR-012 signature, signed key fields | T018, T027 |
| FR-013, FR-014a one event per transaction and status, both routes | T008, T014, T019, T027 |
| FR-014 mapping | T028 |
| FR-015 quick acknowledgement, background processing | T008, T029 |
| FR-016, FR-017 config, unavailable when incomplete | T003, T010, T030, T032 |
| FR-018 references for super admins only | T024, T033, T034 |
| FR-019 docs and frontend handoff | T039, T040, T041a |
| SC-006 no keys leak | T031 |
