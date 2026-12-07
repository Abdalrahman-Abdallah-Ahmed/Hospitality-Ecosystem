# Research: Kashier Payment Sessions (spec 038)

Sources: Kashier developer docs, read 2026-12-06: accept-payments, payment-sessions,
webhooks, webhooks/payloads, refunds, get-started/testing, direct-api/hashing, llms.txt. The
API reference pages for `createPaymentSession` and `getPaymentSession` render only a one-line
description, and `openapi.json` is 404, so some response fields are not documented. Each
decision below says whether it rests on the docs or on an assumption to confirm in test mode
(R11).

## R1. Where Kashier plugs in

- **Decision**: A third driver, `KashierGateway`, registered in `PaymentGateways` as
  `createKashierDriver()` and chosen by `BILLING_GATEWAY_DRIVER=kashier`. It implements the
  existing `PaymentGateway` contract, uses Laravel's `Http` client, and writes nothing to the
  database (contract rule 5).
- **Rationale**: Spec 036 built the contract, attempts, event storage, the processing job,
  confirmation and standing for exactly this. Constitution II: reuse.
- **Alternatives**: Kashier's PHP SDK: none official for payment sessions; the API is two
  calls. A separate Kashier controller or webhook route: rejected, because the generic
  `/api/billing/webhooks/{provider}` already dispatches by driver name.

## R2. Contract change: one new method, `fetchResult()`

- **Decision**: Add `fetchResult(PaymentAttempt $attempt): ?GatewayEventData` to
  `PaymentGateway`. It asks the provider for the attempt's session result and returns the
  same normalized event a webhook would, or `null` while there is no final result. `none`
  throws `OnlinePaymentUnavailable`. `fake` returns what a test set
  (`FakeGateway::willReport(...)`, default `null`).
- **Rationale**: FR-009 needs a check that is idempotent with the webhook. Returning a
  `GatewayEventData` lets the result go through the same storage and job as a webhook
  (R6), so the two routes can never pay twice.
- **Alternatives**: A separate "poll result" value object and code path. Rejected because it
  duplicates `GatewayEvents::apply()`, and the two would drift apart.

## R3. Creating the session

- **Decision**: `POST {base}/v3/payment/sessions`, where `{base}` is
  `https://test-api.kashier.io` in test mode and `https://api.kashier.io` in live mode. The
  headers are `Authorization: <secret key>`, `api-key: <payment API key>` and
  `Content-Type: application/json`. The body:

  | Field | Value |
  | --- | --- |
  | `merchantId` | config |
  | `order` | the **attempt id** (unique per session, as Kashier requires) |
  | `amount` | the order total in major units, as a string with 2 decimals (`"3420.00"`), built from `total_minor` with integer arithmetic |
  | `currency` | the order currency |
  | `type` | `"one-time"` |
  | `paymentType` | `"credit"` |
  | `allowedMethods` | config, default `"card,wallet"` |
  | `defaultMethod` | `"card"` |
  | `enable3DS` | `true` |
  | `saveCard` | not sent: Kashier's firewall refuses any request naming it (403, 2026-12-07) |
  | `retrieveSavedCard` | `false` |
  | `manualCapture` | `false` |
  | `expireAt` | now + `session_minutes` (default 30) |
  | `maxFailureAttempts` | config, default 3 |
  | `merchantRedirect` | `{billing.gateway.return_url}?attempt={attempt id}` |
  | `failureRedirect` | `true` |
  | `serverWebhook` | `{APP_URL}/api/billing/webhooks/kashier`, left out unless `APP_URL` is public HTTPS (Kashier refuses others with `400`) |
  | `customer` | `{ email: owner email, reference: account id }` |
  | `display` | `"ar"` or `"en"`: `/pay` sets the request locale from an optional `lang` (`ar`/`en`), else `Accept-Language`, else `en`; the driver reads `app()->getLocale()` |
  | `interactionSource` | `"ECOMMERCE"` |
  | `description` | the order kind and number, no personal data |
- **Rationale**: These are the fields in Kashier's example body. Nothing is saved: no
  `saveCard` is sent (Kashier's firewall refuses the field with any value) and
  `retrieveSavedCard` is `false`, keeping spec 036's "no saved cards" rule. Sending only the attempt id as `order` matches the path
  already in `GatewayWebhookController`, which reads the order from the attempt when the
  provider sends back only our attempt reference.
- **Response**: Kashier documents only `sessionUrl`. The driver reads the session id from the
  `_id` field when present, otherwise from the last path segment of `sessionUrl`
  (`https://payments.kashier.io/session/<id>`). `CheckoutSession.expiresAt` is the `expireAt`
  we sent. Any non-2xx answer, or a missing `sessionUrl`, throws `GatewayUnavailable`, which
  the controller already turns into `503 payment_provider_unavailable`. *Confirm in test mode
  (R11).*
- **Assumptions**: A 36-character UUID is accepted as `order`; the length limit is not
  documented (R11). `failureRedirect: true` sends the owner back to `merchantRedirect` on
  failure too; the docs show the field but not its meaning (R11).

## R4. Display: full-page redirect

- **Decision**: The frontend sets `window.location` to `checkout_url`. When Kashier sends
  the owner back, it lands on the frontend return route with `?attempt=<id>`. That route
  calls `GET /api/subscription/payment-attempts/{attempt}` until the attempt is final.
- **Rationale**: Clarified in the spec. It needs no iframe message handling, and 3-D Secure
  and wallet pages work unchanged.
- **Redirect query string**: Kashier appends `paymentStatus`, `transactionId`, `signature`
  and other fields. The platform **ignores all of them** and keeps only our own `attempt`
  parameter. Nothing is trusted from the browser (FR-007), so the redirect signature is never
  verified, and the Payment UI hash scheme is not needed.

## R5. Webhook verification and mapping

- **Decision**: `parseWebhook()`:
  1. Reads the `x-kashier-signature` header.
  2. Takes `data.signatureKeys` and sorts it alphabetically.
  3. Builds `key=urlencode(value)` pairs joined with `&`.
  4. Computes HMAC-SHA256 with the **payment API key** and compares the hex digests with
     `hash_equals`, case-insensitive.
  5. Throws `InvalidGatewaySignature` if the header is missing, the payload is malformed, or
     the digest differs.
- **Unsigned key fields**: If `status`, `amount`, `currency` or `merchantOrderId` is missing
  from `signatureKeys`, the driver also throws `InvalidGatewaySignature`. The notification is
  refused and logged, like an unsigned one. The spec's "stored as a mismatch" (FR-012,
  US3-4) is aligned to "refused" in the spec. Rationale: a driver cannot write, and
  storing fields we cannot trust buys nothing. Kashier's documented payload always signs
  these fields.
- **Event id**: `"{event}:{transactionId}:{status}"`. Kashier sends no event id and says to
  key processing on transaction + status. Adding `event` keeps a refund (with its own
  transaction) apart from the payment it refunds.
- **Mapping to `GatewayEventType`** (FR-014):

  | Kashier `event` | `data.status` | Type |
  | --- | --- | --- |
  | `pay`, `capture` | `SUCCESS` | `PAYMENT_SUCCEEDED` |
  | `pay`, `capture`, `reject` | `FAILURE` | `PAYMENT_FAILED` |
  | `refund`, `partial_refund`, `void`, `reversal` | `SUCCESS` | `REFUNDED` (the Kashier event is kept in the payload and the alert) |
  | any | `PENDING` | `OTHER`, ignored: the attempt stays pending |
  | anything else | any | `OTHER` |
- **Other fields**: `attemptId` comes from `merchantOrderId`. `orderId` is left null; the
  controller resolves the order from the attempt. `amountMinor` is the decimal `amount`
  converted with string arithmetic, never a float. `providerReference` is `transactionId`.
  `failureReason` is `transactionResponseCode` plus the English text of
  `transactionResponseMessage`. `payload` is the `data` object with `card` reduced to brand
  and masked number.
- **Acknowledgement**: The existing `200` reply stands. Kashier counts `200` and `409` as
  acknowledged. Its docs say not to send a body, while `apiResponse()` sends a short one.
  Whether Kashier accepts that is to be confirmed with Kashier's "test webhook" button (R11).
  If not, the only change is an empty `200` for every provider in the webhook controller.

## R6. One open session per order (FR-002a)

- **Decision**: `PaymentAttempts::startCheckout()` changes for every driver:
  1. It locks the order, as today.
  2. If a `pending` attempt has a `checkout_url` and `expires_at > now() + 2 minutes`, it
     returns that attempt and URL with no provider call (`200`, `reused: true`).
  3. Otherwise it creates a new attempt and leaves older pending attempts **pending**.
     Today it marks them abandoned; now they stay checkable until FR-010 abandons them.
- **Rationale**: Clarification Q1. The 2-minute margin keeps the owner from being sent to a
  page that is about to expire.
- **Migration path**: The `fake` driver tests that expect the old abandon-on-restart
  behaviour are updated in spec 036's `OrderCheckoutTest`. The behaviour change is listed in
  the latest-changes doc.

## R7. Checking results without a notification (FR-009, FR-010)

- **Decision**: `GET {base}/v3/payment/sessions/{sessionId}/payment` with the
  `Authorization` header. The driver maps a final transaction in the answer to the same
  `GatewayEventData` as R5, so it gets the same `providerEventId`. It returns `null` when the
  session has no final transaction yet.
- **New service method**: `PaymentAttempts::refresh(PaymentAttempt)`:
  1. Calls `fetchResult()`.
  2. Stores the result as a `GatewayEvent` through `firstOrCreate` on
     (provider, provider_event_id), the same insert the webhook does. The controller's insert
     moves into a shared `GatewayEventIntake::record()`.
  3. Applies the event in the same request when it was newly stored (the job's code, run
     inline), so the owner's status read can already show `succeeded`.

  A webhook that arrives later hits the existing row and is acknowledged without being
  processed again.
- **Triggers**:
  1. `GET /api/subscription/payment-attempts/{attempt}` refreshes a pending attempt, at most
     once per 10 seconds per attempt (cache lock), so a polling screen cannot flood Kashier.
  2. `RefreshPendingPaymentAttemptsJob`, scheduled `everyFiveMinutes()->withoutOverlapping()`
     on the `default` lane, refreshes every pending gateway attempt with
     `expires_at + check_hours (24) > now()`. It abandons pending attempts past that.
- **Abandoned attempts**: A later verified success still pays the order. This already holds:
  `succeed()` wins over `abandoned`.
- **Response shape**: Kashier's response is not documented (R11). The driver isolates the
  parsing in one method, covered by a recorded test-mode fixture.
- **Signature**: The answer comes from our own authenticated call over TLS, so it needs no
  signature. It is still checked against the order's amount and currency by
  `GatewayEvents::apply()` (FR-007).

## R8. Configuration and availability (FR-016, FR-017)

- **Decision**: Add `config/billing.php` → `gateway.kashier`:

  | Key | Env | Default |
  | --- | --- | --- |
  | `merchant_id` | `KASHIER_MERCHANT_ID` | none |
  | `secret_key` | `KASHIER_SECRET_KEY` | none |
  | `api_key` | `KASHIER_API_KEY` | none |
  | `mode` | `KASHIER_MODE` | `test` |
  | `session_minutes` | `KASHIER_SESSION_MINUTES` | 30 |
  | `allowed_methods` | `KASHIER_ALLOWED_METHODS` | `card,wallet` |
  | `failed_tries_per_page` (under `gateway`) | `BILLING_GATEWAY_FAILED_TRIES_PER_PAGE` | 3 |

  Two provider-agnostic keys sit under `gateway`: `status_check_minutes` (5) and
  `status_check_hours` (24).
- **Availability**: `available()` is false when any of `merchant_id`, `secret_key` or
  `api_key` is empty, or `mode` is not `test`/`live`. It logs one warning per process, so
  checkout answers `422 online_payment_unavailable` and the webhook route `404`s.
- **Keys**: Read only in the driver, through `config()`. They are never put in exceptions,
  logs, `payload` or resources. A test asserts that no key value appears in stored events or
  responses (SC-006).
- **Currencies**: `supportsCurrency()` accepts `EGP`, `USD`, `GBP` and `EUR`.
- **Test or live mode**: The webhook key differs per mode, so a notification from the other
  mode fails verification (US4-3) with no extra code.

## R9. Dashboard webhook (Clarification Q2)

- **Decision**: In each environment, operators add a Kashier dashboard webhook for the right
  mode, pointing at the same `/api/billing/webhooks/kashier`, subscribed to `refund`,
  `partial_refund`, `void`, `reversal` (and `pay`, which is harmless). This is documented in
  `docs/payments-api-documentation.md` (operator section) and `deploy/` notes.
- **Duplicates**: The same event arriving per session and from the dashboard has the same
  `providerEventId`, so it is processed once (FR-013, FR-014a).
- **Unverified**: Whether a refund made in the dashboard is delivered to the per-session
  `serverWebhook` is not documented. The dashboard webhook covers it either way.

## R10. Owner-facing attempt status (FR-008)

- **Decision**: Add `GET /api/subscription/payment-attempts/{attempt}`. Any admin of the
  account may read it (`SubscriptionPolicy::view`), matching the order list; only the
  account's own attempts are returned (otherwise `404`). It returns:
  - `attempt_id`, `order_id`, `status`, `failure_reason`
  - `order_paid`
  - `checkout_url` and `expires_at`, only while the attempt is pending and its session is
    still open

  It shows no provider name or references (FR-018, spec 036 FR-028). It is a `GET`, so the
  read-only states don't affect it.
- **Failure reason**: `failure_reason` stores Kashier's response code and English message (one
  text column, also shown to super admins). The owner-facing resource shows a localized
  generic text from `lang/{en,ar}/billing.php` (`payment_declined`, `provider_unavailable`) with
  Kashier's English message appended, so Arabic screens are never blank.
- **Payment received notice**: Spec 036's `billing.payment_received` notice already tells
  the owner by email when a payment lands, so nothing new is needed.

## R11. To confirm in Kashier test mode before merge (not blocking the design)

1. The field names in the create-session response (`_id`? `sessionUrl`) and its error shape.
2. The `GET …/sessions/{id}/payment` response: transaction fields and the "no result yet"
   shape.
3. Whether `order` accepts a 36-character UUID.
4. Whether `failureRedirect: true` returns failed payments to `merchantRedirect`.
5. Whether a webhook reply with a short JSON body counts as acknowledged.
6. Whether a dashboard refund is delivered to `serverWebhook` too (informational only).

These are captured as JSON fixtures in `tests/Fixtures/Kashier/` from real test-mode calls
(test cards: Visa `4508750015741019` with 3DS, Mastercard `5123450000000008` with 3DS;
expiry `06/25` approves, `05/25` declines; wallet `01010101010`). The driver tests run
against those fixtures with `Http::fake()`. No test calls Kashier live.
