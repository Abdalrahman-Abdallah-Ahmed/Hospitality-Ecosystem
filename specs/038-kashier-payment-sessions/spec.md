# Feature Specification: Kashier Payment Sessions

**Feature Branch**: `038-kashier-payment-sessions`

**Created**: 2026-12-06

**Status**: Draft

**Input**: User description: "Start the payment gateway integration with Kashier (https://developers.kashier.io/docs/accept-payments), using Payment Sessions and step 2 'send the customer to pay' (https://developers.kashier.io/docs/accept-payments/payment-sessions#step-2-send-the-customer-to-pay). Embed the session in an iframe, or suggest the best approach."

## Scope

Spec 036 built the provider-agnostic gateway contract, attempts, webhook intake, payments and
billing suspension, with only the `none` and `fake` providers. This spec binds the **first real
provider, Kashier**, behind that contract, using Kashier's hosted Payment Sessions. Nothing
outside the Kashier adapter, its configuration and the owner's payment screen changes
(spec 036, SC-007).

| In this spec | Elsewhere / not now |
| --- | --- |
| Creating a Kashier payment session for an unpaid order and giving the owner its payment page | Orders, amounts, VAT: **spec 034** |
| Sending the owner to Kashier's hosted payment page (full-page redirect) | Payment records, confirmation, grace and billing suspension: **spec 036** (unchanged) |
| Receiving and verifying Kashier's payment notifications | Saving cards, automatic charges: withdrawn (spec 036 revision), and stays out |
| Confirming a payment's result directly with Kashier when no notification has arrived | Refunds issued from the platform: post-MVP; Kashier refund notices are only recorded (spec 036 FR-016) |
| The "return" step after paying: showing the owner a pending, paid or failed result | Guest-side payments (folios, activity bookings): post-MVP |
| Test and live modes, chosen by configuration | Kashier's display-currency conversion: not used |

## Clarifications

### Session 2026-12-06

- Q: How is the Kashier payment page shown to the owner? → A: A full-page redirect to Kashier's hosted page, then a return to the billing screen. No iframe.
- Q: What happens when the owner starts a payment again while the order has an open, unexpired session? → A: The same session is reused; at most one open session per order.
- Q: How do Kashier notifications reach the platform? → A: Both: the address set on each session and a webhook configured once in the Kashier dashboard (for refunds and reversals made there).
- Q: Which payment methods does the Kashier page offer? → A: Card (with 3-D Secure) and mobile wallet; configurable.
- Q: How does the platform check Kashier for a result with no notification? → A: When the owner's screen asks, and every 5 minutes for pending attempts until 24 hours after session expiry; then abandoned.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - The owner pays an order through Kashier (Priority: P1)

The account owner opens an unpaid order (a first period, a renewal, an upgrade, a hotel added,
a top-up, or an adjustment) and chooses to pay. The platform opens a Kashier payment session for
exactly that order's amount and currency and shows the owner Kashier's payment page. The owner
pays by card (with 3-D Secure when the card needs it) or mobile wallet. When
Kashier confirms the payment, the order is paid once and its effects follow (activation, top-up
credits, lifting a billing suspension), exactly as spec 036 already does for any provider.

**Why this priority**: This is the feature. Until it exists, every payment depends on a super
admin recording it by hand.

**Independent Test**: In Kashier test mode, an owner with a pending first order starts a
payment, pays with a Kashier test card, and within a minute the subscription is `active` and
the order shows Kashier's transaction reference, with no super admin action.

**Acceptance Scenarios**:

1. **Given** an unpaid order in a currency Kashier accepts and Kashier configured, **When** the
   owner starts a payment, **Then** they get a Kashier payment page for that order's exact total
   and currency, and a payment attempt is recorded as `pending`.
2. **Given** the owner pays successfully, **When** Kashier's notification arrives, **Then** the
   order becomes paid with Kashier's transaction reference and the order's effects happen once.
3. **Given** an order with an open, unexpired Kashier session, **When** the owner starts a
   payment again, **Then** they are sent back to that same session; no new session or attempt is
   created until it expires, fails or is abandoned.
4. **Given** an order whose currency Kashier does not accept, **When** the owner asks to pay,
   **Then** they get a clear "this currency cannot be paid online" answer and the order stays
   payable by hand.
5. **Given** Kashier cannot be reached when the session is created, **Then** the owner gets
   a "try again later" answer, the attempt is recorded as failed, and nothing else changes.
6. **Given** an admin who is not the owner, or an impersonation session, **Then** starting a
   payment is refused (spec 036 FR-010).

---

### User Story 2 - The owner sees the result after paying (Priority: P1)

When the owner finishes on Kashier's page (paid, failed, or closed), they land back in the
billing screen, which shows the result of that attempt: **paid**, **failed** (with Kashier's
reason in plain words and a way to try again) or **processing** while the confirmation has not
arrived yet. What the owner sees on the return step is never what pays the order: only a
verified confirmation from Kashier does.

**Why this priority**: Without a clear result, owners pay twice or contact support.

**Independent Test**: Return to the billing screen from a successful test payment before the
notification is delivered: the attempt shows "processing"; once it arrives, it shows "paid".
Tamper with the return link: the order stays unpaid.

**Acceptance Scenarios**:

1. **Given** the owner returns from Kashier, **When** the confirmation has already arrived,
   **Then** the attempt shows `succeeded` and the order paid.
2. **Given** the owner returns before the confirmation arrives, **Then** the attempt shows as
   processing, and the platform asks Kashier directly for that session's result; a verified
   success from that check confirms the order the same way a notification does.
3. **Given** a forged or altered return link claiming success, **Then** nothing is paid.
4. **Given** the owner returns after a failed or cancelled payment, **Then** the attempt shows
   `failed` with a readable reason and the owner can start a new payment.

---

### User Story 3 - Kashier's notifications are verified and processed once (Priority: P1)

Kashier sends a server notification for each transaction event (payment, refund, reversal,
rejection). The platform accepts only notifications whose Kashier signature verifies, stores each
transaction event once, and processes it through spec 036's event handling. A repeated
notification is acknowledged and ignored.

**Why this priority**: Money correctness depends on it; Kashier resends notifications and
anyone can post to a public address.

**Independent Test**: Send one signed Kashier success notification three times and one with a
wrong signature: one payment, one confirmation, the unsigned one refused and logged.

**Acceptance Scenarios**:

1. **Given** a notification with a missing or wrong signature, **Then** it is refused, not
   stored as an event, and logged to error tracking (spec 036 FR-012).
2. **Given** a verified notification seen for the first time, **Then** it is acknowledged at
   once, stored, and processed in the background.
3. **Given** the same transaction event again, **Then** it is acknowledged and not processed
   again.
4. **Given** a verified success whose amount or currency differs from the order, **Then** it is
   stored as a mismatch and the order stays unpaid; a notification whose signed fields do not
   include the amount, currency, status and order reference is refused and logged.
5. **Given** a pending status, **Then** the attempt stays pending and nothing is paid.
6. **Given** a refund, partial refund, reversal or void notification, **Then** it is stored,
   linked to its payment and alerted to super admins, changing no state (spec 036 FR-016).
7. **Given** a notification for an attempt reference the platform does not know, **Then** it is
   stored as unmatched for super admins.

---

### User Story 4 - Operators switch between test and live Kashier (Priority: P2)

The platform team configures Kashier's merchant identity, keys and mode (test or live) per
environment. Development and staging use test mode with Kashier test cards; production uses
live mode. A misconfigured environment refuses to start payments instead of sending owners to a
broken page.

**Why this priority**: Needed to ship safely, but only once the payment flow exists.

**Independent Test**: Start a payment with Kashier selected but a missing key: the owner gets
"online payment is not available" and the error is logged; set the keys and it works.

**Acceptance Scenarios**:

1. **Given** Kashier selected with complete test-mode settings, **Then** sessions are created
   in test mode and the payment page shows Kashier's test mode.
2. **Given** Kashier selected with incomplete settings, **Then** online payment is reported
   unavailable and the problem is logged; manual recording still works.
3. **Given** a test-mode notification arriving at a live-mode environment (or the reverse),
   **Then** it does not verify and is refused.

---

### User Story 5 - Super admins can follow a Kashier payment (Priority: P3)

In the super-admin account view (spec 036), each Kashier attempt shows its Kashier session and
transaction references, status, failure reason and the notifications received for it, so support
can match a customer's bank statement to an order.

**Why this priority**: Support convenience; spec 036 already shows attempts and events.

**Independent Test**: After a test payment, the super-admin view lists the attempt with its
Kashier references and the stored notification.

**Acceptance Scenarios**:

1. **Given** a Kashier payment, **Then** the super admin sees Kashier's order and transaction
   references on the payment and the attempt.
2. **Given** a hotel user, **Then** they never see Kashier's raw notification or keys
   (spec 036 FR-028).

---

### Edge Cases

- **Session expires unused**: each session has an expiry (default 30 minutes, config); after it
  the owner can start a new session at once, while the old attempt keeps being checked until it
  is abandoned (FR-010).
- **Owner closes the page mid-payment**: the attempt stays pending until the session expires,
  a notification arrives, or the direct status check answers.
- **Kashier confirms after the session expired or the attempt was marked abandoned**: a verified
  success still pays the order (money was taken); it is never discarded.
- **Two attempts both succeed** (rare, since an open session is reused: e.g. a new session was
  opened after the first expired while its payment was still settling): the first confirms the
  order; the second is kept as a duplicate payment and alerted to super admins for a refund by
  hand.
- **3-D Secure challenge**: the bank's challenge page completes inside the payment flow; if it
  fails, the attempt fails with Kashier's reason.
- **Repeated failed card tries in one session**: Kashier's own limit on failed tries per session
  applies (config, default 3); after it the session ends and the owner starts a new one.
- **Notification arrives before the session creation response was saved**: matched by the
  platform's attempt reference sent to Kashier, not by Kashier's session id (spec 036 edge case).
- **Order voided while a session is open**: a later verified success is kept as a duplicate
  payment and alerted for a refund; the void stands.
- **Amount formatting**: the amount sent to Kashier is the order's minor units converted exactly;
  any rounding difference makes the payment a mismatch, never a partial payment.
- **Kashier is down when the owner returns**: the attempt shows processing; the next notification
  or the scheduled status check settles it.

## Requirements *(mandatory)*

### Functional Requirements

**Creating a session**

- **FR-001**: The platform MUST offer Kashier as a configurable payment provider behind the
  spec 036 gateway contract; nothing Kashier-specific may appear outside its adapter and
  configuration.
- **FR-002**: Starting a payment MUST create one Kashier payment session per attempt for the
  order's exact total and currency, carrying the platform's attempt reference (which identifies the order), the
  owner's email, the page language (Arabic or English: the `lang` the owner's screen sends with
  the pay request, else the browser's preferred language, else English), a session expiry, the
  allowed payment methods (card and mobile wallet by default, config), and the return and
  notification addresses.
- **FR-002a**: An order MUST have at most one open Kashier session. Starting a payment while one
  is open and unexpired MUST return that same session's page; a new session is created only once
  the open one has expired, failed or been abandoned.
- **FR-003**: The session MUST be a one-time payment that never saves or reuses the payer's card
  (spec 036: the platform keeps no card or provider token).
- **FR-004**: Only orders in a currency Kashier accepts for payment sessions (EGP, USD, GBP, EUR)
  MUST be payable through Kashier; others get a clear refusal.
- **FR-005**: The owner MUST receive Kashier's payment page address and the attempt id.
- **FR-006**: The owner MUST be sent to Kashier's hosted payment page by a full-page redirect
  and brought back to the billing screen afterwards. The page is not embedded in an iframe.

**Result and confirmation**

- **FR-007**: An order MUST be paid only by a verified Kashier result: a signed notification, or
  the platform's own direct status check with Kashier. Neither the return link nor any message
  from the payment page in the browser may pay an order.
- **FR-008**: The owner MUST be able to read the status of their attempt (`pending`, `succeeded`,
  `failed`, `abandoned`) with a readable failure reason, for the return step.
- **FR-009**: The platform MUST ask Kashier directly for a pending attempt's result when the
  owner's screen asks for its status, and on a schedule every 5 minutes (config) for every
  pending attempt, until 24 hours (config) after its session expiry. A verified answer is handled
  exactly like a notification (idempotent with it).
- **FR-010**: A pending attempt with no result 24 hours after its session expiry MUST become
  `abandoned` and is no longer checked; a later verified success still pays the order.

**Notifications**

- **FR-011**: Kashier notifications MUST be verified with Kashier's signature using the
  configured key, over exactly the fields Kashier says it signed; an unverifiable notification
  is refused and logged.
- **FR-012**: The platform MUST act only on the status, amount, currency and order reference
  when Kashier signed them; a notification that does not sign all four is refused and logged
  like an unsigned one (plan R5).
- **FR-013**: Each Kashier transaction event MUST be stored once, keyed by Kashier's transaction
  and its status; repeats are acknowledged and not processed again.
- **FR-014**: Kashier's results MUST be mapped to spec 036's event types: success to payment
  succeeded, failure or rejection to payment failed, refund and partial refund to refunded,
  reversal and void to refunded with the kind recorded, pending to no change, anything else to
  other.
- **FR-014a**: Notifications MUST be accepted both from the address named on each session and
  from the webhook configured in the Kashier dashboard; the same transaction event arriving by
  both routes is processed once (FR-013).
- **FR-015**: Notifications MUST be acknowledged quickly with no response body, and processed in
  the background (spec 036 FR-014).

**Configuration and modes**

- **FR-016**: Merchant identity, keys, mode (test/live), session expiry, allowed methods and the
  failed-tries limit MUST be configuration; keys are never written to logs, responses, events or
  the audit trail.
- **FR-017**: With Kashier selected but its settings incomplete, the platform MUST answer
  "online payment is not available" and log the problem.

**Visibility**

- **FR-018**: Payments and attempts made through Kashier MUST keep Kashier's session, order and
  transaction references, visible to super admins and never to hotel users beyond what spec 036
  already shows them.
- **FR-019**: The payment API documentation and the frontend handoff MUST describe the payment
  page display, the return step and the status polling.

### Key Entities *(include if feature involves data)*

- **Payment attempt (spec 036, used as is)**: one Kashier session for one order; gains Kashier's
  session reference and expiry; status `pending`, `succeeded`, `failed`, `abandoned`.
- **Gateway event (spec 036, used as is)**: one verified Kashier transaction event; its key is
  Kashier's transaction and status.
- **Payment (spec 036, used as is)**: method `gateway`, provider `kashier`, reference Kashier's
  transaction id.
- **Kashier settings**: merchant id, keys, mode, expiry, allowed methods, failed-tries limit;
  configuration only, not stored per account.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: In Kashier test mode, an owner goes from "unpaid order" to "paid and service
  active" in under 3 minutes with no super admin involvement (spec 036 SC-001, now checked for
  real).
- **SC-002**: 95 % of successful payments show as paid on the return step within 30 seconds of
  the owner returning, and 100 % within 5 minutes even with no notification and no owner
  returning (the scheduled status check).
- **SC-003**: Replaying any Kashier notification any number of times produces exactly one
  payment and one set of effects.
- **SC-004**: No order is ever paid by an unsigned notification, an altered return link, or a
  browser message (verified by tests for each).
- **SC-005**: Switching between `none`, `fake` and Kashier needs only configuration; spec 036's
  existing payment tests pass unchanged, except the intended open-session change (FR-002a).
- **SC-006**: Zero Kashier keys appear in logs, responses or stored events (verified by a test).

## Assumptions

- **Display (decided 2026-12-06)**: a **full-page redirect** to Kashier's
  hosted payment page, returning to the billing screen. It is the most robust choice: bank
  3-D Secure pages and wallets work without restriction, nothing depends on the browser allowing
  a third-party frame, and the return step is a normal page load. An embedded iframe gives a
  smoother look but makes the frontend handle Kashier's in-frame messages (including following
  the 3-D Secure redirect itself) and is more fragile on mobile Safari and with strict privacy
  settings. Both use the same session address, so the backend is identical and the frontend can
  add embedding later with no backend change.
- Notifications reach spec 036's existing public webhook endpoint under the provider name
  `kashier`, both as the per-session notification address and as a webhook configured once per
  environment (test and live) in the Kashier dashboard for refund, reversal and void events.
  Setting up the dashboard webhook is a deployment step, documented for operators.
- Kashier's notification signature is keyed with the Payment API key, not the secret key, as
  Kashier documents; both are configured.
- Plan and top-up prices are in EGP or USD, both accepted by Kashier payment sessions.
- Kashier fees are not shown to hotel users and are not deducted from the recorded payment; the
  recorded amount is the order total.
- Refunds are made by a super admin in Kashier's dashboard; the platform records Kashier's refund
  notification only (spec 036).
- Card data never touches the platform; card handling and PCI scope stay with Kashier.
- The frontend (separate project) builds the pay button, the payment page display and the return
  screen from the handoff described in FR-019.
