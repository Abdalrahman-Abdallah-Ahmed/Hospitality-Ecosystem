# Feature Specification: Payment Gateway Contract & Billing Suspension

**Feature Branch**: `036-payment-gateway-suspension`

**Created**: 2026-12-05

**Status**: Draft

**Input**: User description: "SPEC-112 Payment Gateway Contract & Billing Suspension (master plan v1.1, Phase 15, decisions D26, D29, D30, D32). Build a provider-agnostic payment gateway contract (checkout, payment-method setup, charge, webhook events, invoices/receipts) with no provider bound in MVP, a webhook intake with idempotent events, and manual payment recording by a super admin. A failed or unpaid platform charge starts a 14-day grace period with full service and warnings, then a billing suspension: a typed reason, distinct from a manual suspension, that makes the account read-only, lifts automatically when payment arrives, and never lifts a manual suspension. Grace length is config. Decide whether grace allows top-ups. Builds on spec 034 (orders, `SubscriptionPayments::confirmPaid`, the `grace` and `billing_suspended` states) and spec 035 (top-up orders, notices)."

## Revision 2026-12-05: manual payment only

To avoid security risk, the platform saves no payment method and charges nothing on its own. The owner pays every order by hand on the provider's checkout page, or a super admin records a payment. Withdrawn: User Story 5 (saving a payment method), FR-023a (the one automatic charge), the owner's "charge the saved method" option, the `method_saved` and `method_removed` events, and the `billing.payment_failed` notice. An order still falls overdue at its due date.

Also withdrawn the same day: **grace by default**. `billing.grace_days` is 0, so an account becomes `billing_suspended` (read-only) as soon as an order falls overdue, 7 days after it was issued. Grace stays available as a setting (`BILLING_GRACE_DAYS`). Where the sections below say otherwise, this revision wins.

## Clarifications

### Session 2026-12-05

- Q: When does an unpaid platform order become overdue? → A: At once if a saved method's automatic charge fails; otherwise when a configurable payment window (default 7 days from the order's creation) passes with the order unpaid.
- Q: Can the owner buy a top-up during grace? → A: Yes. Top-ups are allowed in `active` and `grace`; refused in trial and in read-only states (`expired`, `billing_suspended`).
- Q: What happens to subscription periods while an account is billing-suspended? → A: They pause: no renewal, no new orders, no plan credits. When the suspension lifts, a new period starts from the lift date with its own order, so debt never grows during suspension.
- Q: How long can an account stay billing-suspended? → A: 60 days (config). Still unpaid after that, the subscription becomes `expired`; the overdue orders stay due, and coming back means choosing a plan and paying a first order, as for an expired trial.
- Q: Is a failed automatic charge retried? → A: No. One attempt only. On failure the owner gets an email and an in-app notification that the payment failed and that they must pay the order themselves (checkout).
- Q: What happens when a paid platform order is refunded or charged back? → A: It is recorded and linked to its payment, and super admins are alerted by email and in the super-admin views; no state changes. A super admin decides (adjustment order or manual suspension).

## Scope

Spec 034 decides **what is owed** (orders) and spec 035 what a paid top-up grants. This spec
decides **how it gets paid** and **what happens when it is not**.

| In this spec | Elsewhere |
| --- | --- |
| A provider-agnostic gateway contract: checkout for an order, saving a payment method, charging a saved method, receiving gateway events, linking the provider's receipt | Binding a real provider — post-MVP (D26) |
| Webhook intake: verified, stored once per gateway event, processed idempotently | Orders, their amounts and VAT — **spec 034** |
| A payment record for every confirmed payment, by gateway or by hand | Granting top-up credits once paid — **spec 035** (already called from the payment confirmation) |
| Manual payment recording by a super admin, with method and reference | Manual (platform) suspension — unchanged, spec 027/028 era |
| Overdue platform orders, the grace period, billing suspension and its automatic lift | Formal tax invoices / e-invoicing — post-MVP |
| Notices for overdue, grace, suspension and lift | Refunds and chargebacks changing service — recorded only |
| Whether top-ups can be bought in grace | Guest-side payments and folios — post-MVP |

## User Scenarios & Testing *(mandatory)*

### User Story 1 - The owner pays an order online (Priority: P1)

The account owner sees what the account owes (unpaid orders: a first period, a renewal, an
upgrade, a hotel added, a top-up) and starts a payment for one of them. The platform asks the
configured payment provider for a checkout and sends the owner there. When the provider later
reports the payment succeeded, the order becomes paid exactly once, and what spec 034 and 035
attach to that happens: a first-period order activates the plan, a top-up grants its credits.

**Why this priority**: Without a way to collect money, every paid plan depends on a super
admin marking orders by hand.

**Independent Test**: With the fake driver configured, an owner of a trial account with a
pending first order starts checkout, the fake driver reports success, and the subscription
is `active` with its first period's credits granted; reporting the same success again changes
nothing.

**Acceptance Scenarios**:

1. **Given** an unpaid order, **When** the owner starts a payment for it, **Then** they get a
   checkout link from the provider and the order is marked as having a payment in progress; no
   state changes yet.
2. **Given** a checkout in progress, **When** the provider reports the payment succeeded,
   **Then** the order becomes paid with the provider's reference, a payment record is kept, and
   the order's effects (activation, top-up credits) happen once.
3. **Given** the provider sends the same success event twice, or sends it after the order was
   marked paid by hand under the same reference, **Then** nothing changes the second time.
4. **Given** the provider reports the payment failed or the owner abandoned the checkout,
   **Then** the order stays unpaid, the attempt is recorded as failed, and the owner can start
   again.
5. **Given** no provider is configured (the MVP default), **When** the owner asks to pay,
   **Then** they get a clear "online payment is not available, contact support" answer and the
   order stays payable by hand.
6. **Given** an admin who is not the owner, **When** they ask to pay, **Then** they are
   refused; they can still see the unpaid orders.

---

### User Story 2 - An unpaid platform charge leads to grace, then billing suspension (Priority: P1)

A platform order of an already-paying account (a renewal, an upgrade, a hotel added, or a
super admin's adjustment) that is still unpaid when it falls overdue, or whose automatic charge
fails, puts the subscription in `grace`. Service is unchanged during grace and the owner and
admins are warned. If grace ends with the order still unpaid, the subscription becomes
`billing_suspended`: the account is read-only and AI stops, exactly like an expired trial, and
the reason shown is "billing", not a manual suspension.

**Why this priority**: Renewals and upgrades apply without waiting for payment (spec 034);
grace and suspension are what make unpaid charges have a consequence.

**Independent Test**: Renew an active account whose renewal order stays unpaid; once it is
overdue the subscription is `grace`; after the grace length it is `billing_suspended`, a write
gets `402` with a billing reason, and an AI call is refused.

**Acceptance Scenarios**:

1. **Given** an active subscription with an unpaid renewal order, **When** the order becomes
   overdue (its payment window, 7 days by default, has passed), **Then** the subscription moves to `grace`
   with a grace end date (14 days later by default, config), and a notice goes to the owner and
   every admin of the account.
2. **Given** a saved payment method, **When** the automatic charge of a renewal fails, **Then**
   the subscription moves to `grace` at once and the notice names the failure.
3. **Given** an account in `grace`, **Then** every screen, write and AI feature works as in
   `active`; the subscription view shows the overdue amount and the grace end date.
4. **Given** grace with reminders configured (by default 7 days and 1 day before its end),
   **Then** a reminder notice goes out at each.
5. **Given** grace ends with an overdue order still unpaid, **Then** the subscription becomes
   `billing_suspended`; every write except paying and choosing a plan answers `402` with reason
   `billing_suspended`; optional AI and guest AI replies are refused as for a read-only account;
   reads and logins still work.
6. **Given** a billing suspension, **Then** it does not set or clear the account's manual
   suspension, and the super-admin account view shows both separately.

---

### User Story 3 - Payment lifts a billing suspension automatically (Priority: P1)

When every overdue platform order of an account in `grace` or `billing_suspended` is paid (by
the gateway or by hand), or voided by a super admin, the subscription returns to `active` on its
own. A manual suspension on the same account stays exactly as it was.

**Why this priority**: An owner who pays must get their service back without waiting for
support.

**Independent Test**: Pay the only overdue order of a billing-suspended account; the next
write succeeds and AI works. Repeat on an account that is also manually suspended: the billing
state clears but the account is still refused by the manual suspension.

**Acceptance Scenarios**:

1. **Given** `grace` or `billing_suspended` with one overdue order, **When** that order is
   paid, **Then** the subscription is `active` at once and a "service restored" notice goes out.
2. **Given** two overdue orders, **When** only one is paid, **Then** the state does not change.
3. **Given** a manual suspension and a billing suspension on one account, **When** the overdue
   order is paid, **Then** the billing suspension lifts and the manual one remains.
4. **Given** a super admin voids the overdue order, **Then** the same lift happens.
5. **Given** a billing suspension lifted, **Then** renewal resumes on the subscription's own
   schedule (see FR-019).

---

### User Story 4 - A super admin records a payment by hand (Priority: P2)

Until a provider is bound, and afterwards for bank transfers, a super admin records that an
order was paid: method (bank transfer, cash, cheque, other), the reference, and the date
received. It goes through the same confirmation as a gateway payment, so activation, top-up
credits and lifting grace or suspension all follow.

**Why this priority**: This is the only way money is recorded in MVP (D26).

**Independent Test**: Record a bank transfer for a billing-suspended account's overdue order;
the account is `active`, the payment record shows the method, reference and super admin.

**Acceptance Scenarios**:

1. **Given** an unpaid order, **When** a super admin records a payment with method and
   reference, **Then** the order is paid, a payment record is kept with the super admin as actor,
   and the effects follow.
2. **Given** the same order and reference again, **Then** nothing changes; a different
   reference on a paid order is refused (`409`), as today.
3. **Given** a voided order, **Then** recording a payment is refused.
4. **Given** an impersonation session, **Then** recording a payment is impossible (it is a
   super-admin route, not a hotel route).

---

### User Story 5 - The owner saves a payment method for renewals (Priority: P2)

The owner can save a card (or whatever the provider offers) through the provider's own setup
page. Renewal, upgrade and hotel-added orders are then charged to it automatically when they
are created; only failures need the owner.

**Why this priority**: Saves owners a manual payment every period, but plain checkout already
works without it.

**Independent Test**: With the fake driver, save a method, renew, and the renewal order is
paid without the owner doing anything; make the fake driver decline and the account is in
`grace`.

**Acceptance Scenarios**:

1. **Given** the owner starts payment-method setup, **Then** they get the provider's setup link;
   when the provider confirms, the account shows a masked description (brand, last digits,
   expiry) and nothing sensitive is stored.
2. **Given** a saved method, **When** a platform order is created, **Then** the platform asks the
   provider to charge it once; success confirms the order. Failure starts grace, is never retried,
   and the owner is told by email and in-app that the payment failed and they must pay it
   themselves.
3. **Given** the owner removes the saved method, **Then** later orders wait for a manual payment.
4. **Given** a top-up order, **Then** it is charged only if the owner started it as a purchase
   (it is never charged silently).

---

### User Story 6 - Webhook events are received safely and once (Priority: P2)

The provider tells the platform about payments through webhook events. Each one is verified
by the provider's signature, stored once by its event id, and processed in the background; a
repeated or out-of-order event never pays twice or undoes a payment.

**Why this priority**: Gateways resend events and can be spoofed; correctness of money depends
on this.

**Independent Test**: Send the same signed success event three times and one with a bad
signature: one payment record, one confirmation, the bad one refused and logged.

**Acceptance Scenarios**:

1. **Given** an event with a missing or wrong signature, **Then** it is refused, nothing is
   stored as an event, and the refusal is written to the application log (error tracking), not
   the audit log, so unsigned traffic cannot flood it.
2. **Given** a valid event seen for the first time, **Then** it is stored and acknowledged at
   once, and processed in the background.
3. **Given** a valid event already stored, **Then** it is acknowledged and not processed again.
4. **Given** an event that names an unknown order, **Then** it is stored as unmatched and shown
   to super admins; nothing changes.
5. **Given** a "failed" event arriving after a "succeeded" event for the same attempt, **Then**
   the order stays paid.
6. **Given** a refund or dispute event, **Then** it is stored, linked to its payment, and
   notified to super admins; it changes no subscription state (handled by hand in MVP).

---

### User Story 7 - Super admins see and steer collection (Priority: P3)

A super admin sees, per account, the payment records, payment attempts, received events and
the grace or billing-suspension dates, and a platform list of accounts in `grace` or
`billing_suspended` with the amount overdue. They can extend a grace period with a reason.

**Why this priority**: Support needs to answer "why is this account read-only?" and give a
customer a few days.

**Independent Test**: Extend an account's grace by 7 days with a reason; it stays in grace past
the original date, and the event log shows who and why.

**Acceptance Scenarios**:

1. **Given** an account in `grace`, **When** a super admin extends it to a later date with a
   reason, **Then** the grace end moves and the change is in the event log.
2. **Given** an account in `billing_suspended`, **When** a super admin wants to restore service
   without payment, **Then** they void the overdue order (an adjustment, spec 034) or record a
   payment; there is no separate "lift" that leaves a debt hiding behind an active state.
3. **Given** the overdue list, **Then** it shows each account, its state, overdue total per
   currency, oldest overdue date, and grace end.

---

### Edge Cases

- **Order created during grace or billing suspension** (another renewal, a hotel added): it
  becomes another overdue order; grace is not restarted or extended by it.
- **Trial or expired account with an unpaid first order**: never enters `grace`; the first order
  only activates (spec 034). Its checkout works the same way.
- **Cancelled subscription with an overdue order**: stays `cancelled` until period end, then
  `expired` as today; the order stays payable and is shown as overdue.
- **Choosing a plan in `grace` or `billing_suspended`**: allowed for the owner (spec 034); the
  overdue amount is not waived and the state does not change until it is paid. After a billing
  suspension has expired the account, choosing a plan waits for the overdue orders (FR-019a).
- **Top-up during grace**: allowed, so the hotels keep AI running while the debt is open; the
  top-up is a separate order and does not affect grace. In `billing_suspended` it is refused.
- **A paid top-up order never starts or ends grace**: only platform orders (first period,
  period, upgrade, hotel added, adjustment) count as overdue.
- **Payment of an order in another currency than the provider supports**: refused at checkout
  with a clear message; manual recording still works.
- **Provider reports an amount different from the order total**: the event is stored as a
  mismatch, the order stays unpaid, super admins are notified.
- **Webhook arrives before the checkout response was saved**: matched by the order reference the
  platform gave the provider, not by the attempt id.
- **Grace end falls while a payment is in progress**: the account is suspended anyway; a later
  success lifts it.
- **Manual suspension lifted while billing-suspended**: the account stays read-only for billing.
- **Account deleted**: its events and payment records stay for audit.

## Requirements *(mandatory)*

### Functional Requirements

**Gateway contract**

- **FR-001**: The platform MUST talk to payment providers only through one provider-agnostic
  contract covering: start a checkout for an order, start payment-method setup, charge a saved
  method for an order, verify and read a webhook event, fetch a receipt link for a payment. No
  provider-specific field may appear outside a provider's adapter.
- **FR-002**: MVP MUST ship with no real provider bound, a "none" provider that answers every
  payment request with "online payment not available", and a fake driver used by the test
  suite that can succeed, fail, or send events on demand.
- **FR-003**: The active provider MUST be chosen by configuration; switching it MUST NOT need a
  change outside its adapter and configuration.

**Payments and attempts**

- **FR-004**: Every confirmed payment, whether from the gateway or recorded by hand, MUST produce
  one payment record: order, amount, currency, method (`gateway`, `bank_transfer`, `cash`,
  `cheque`, `other`), provider name when a gateway was used, provider reference, received date,
  and the actor (super admin) for manual records.
- **FR-005**: Every gateway checkout or charge MUST be kept as a payment attempt with its status
  (`pending`, `succeeded`, `failed`, `abandoned`) and failure reason; attempts are never deleted.
- **FR-006**: Confirming a payment MUST go through the single payment confirmation that spec 034
  already uses, keeping its idempotency (same order + same reference = no change; different
  reference on a paid order = `409`; voided order = refused).
- **FR-007**: The confirmed amount MUST equal the order total and currency; anything else is
  stored as a mismatch and does not pay the order.
- **FR-008**: Partial payments are not supported: an order is unpaid or paid in full.

**Owner surfaces**

- **FR-009**: Admins of the account MUST be able to list its unpaid orders with their overdue
  date and total, and see the account's payment records and saved-method description.
- **FR-010**: Only the account owner MUST be able to start a checkout, set up or remove a saved
  method; not during an impersonation session.
- **FR-011**: Paying (checkout, saved-method setup) MUST keep working in every subscription
  state, including read-only ones (`expired`, `billing_suspended`).

**Webhooks**

- **FR-012**: The webhook endpoint MUST reject events whose provider signature does not verify,
  without storing them as events, and log the refusal.
- **FR-013**: Each verified event MUST be stored once by provider and provider event id; a
  repeat MUST be acknowledged and not processed again.
- **FR-014**: Events MUST be acknowledged promptly and processed by queued work running for the
  event's account; an event that cannot be matched to an order is stored as unmatched.
- **FR-015**: Out-of-order events MUST NOT undo a confirmed payment.
- **FR-016**: Refund and dispute (chargeback) events MUST be stored, linked to their payment, and
  alerted to super admins by email and in the super-admin account and overdue views, without
  changing the order's paid status or any subscription state.

**Grace and billing suspension**

- **FR-016a**: A platform order MUST become overdue when its automatic charge to a saved method
  fails, or otherwise when the payment window (config, default 7 days after the order is created)
  passes with the order unpaid. The order's overdue date is shown to admins.
- **FR-017**: A platform order (`period`, `upgrade`, `hotel_added`, or a positive `adjustment`;
  never a `first_period` or `topup` order) of an `active` subscription that is unpaid when
  it becomes overdue, or whose automatic charge fails, MUST move the subscription to `grace` with
  a grace end of the overdue moment plus the configured grace length (default 14 days).
- **FR-018**: When grace ends with any overdue platform order unpaid, the subscription MUST move
  to `billing_suspended`. `billing_suspended` MUST join the read-only states: writes answer `402`
  with reason `billing_suspended` (except paying and the routes already exempt), and AI is
  refused as for `expired`.
- **FR-019**: While `billing_suspended`, periods MUST NOT renew and no plan credits are granted;
  when the suspension lifts, a new period starts from the lift date with its own order. The
  period that was running when suspension began still ends on its own date (its plan credits
  expire then, as usual).
- **FR-019a**: An account still `billing_suspended` after the configured suspension length
  (default 60 days) MUST move to `expired`. Its overdue orders stay due and visible. While any of
  them is unpaid and not voided, the owner MUST NOT be able to choose a new plan (the answer
  names the overdue total); once they are paid or voided, reactivation works as for an expired
  trial (a first order, activation on payment). Paying an overdue order of an `expired` account
  records the payment and changes no state. A notice goes out 7 days before and at expiry.
- **FR-020**: When an account in `grace` or `billing_suspended` has no overdue platform order left
  (paid or voided), the subscription MUST return to `active` at once, in the same transaction as
  the payment or void.
- **FR-021**: Billing suspension MUST NOT read or write the manual suspension fields, and lifting
  either MUST NOT lift the other. Responses MUST let a client tell them apart.
- **FR-022**: A super admin MUST be able to extend a grace end to a later date with a reason;
  shortening or ending grace early is not offered.
- **FR-023**: Every state change in this spec MUST be recorded in the event log with its trigger
  (overdue order, failed charge, grace end, payment, void, extension).

**Notices**

- **FR-023a**: A platform order MUST be charged to a saved method at most once. A failed charge
  MUST NOT be retried automatically; the owner pays it by checkout, or a super admin records it.
- **FR-024**: The owner and every admin of the account MUST get a notice, by email and in-app
  (the notification list of spec 035), when grace starts, at each configured reminder before
  grace ends (default 7 and 1 days), when billing suspension starts, and when service is
  restored. A failed automatic charge MUST notify the owner by email and in-app, saying the
  payment failed and that they must pay the order themselves, with a way to start checkout. A
  successful payment also notifies the owner.

**Top-ups**

- **FR-025**: Buying a top-up MUST be allowed in `active` and `grace`, and stay refused in trial
  and in read-only states (`expired`, `billing_suspended`).

**Super admin**

- **FR-026**: A super admin MUST be able to record a manual payment (method, reference, received
  date, optional note) for any unpaid, non-voided order; it replaces the current "mark paid"
  action, which keeps working as a manual record with method `other`.
- **FR-027**: A super admin MUST be able to see, per account, payment records, attempts, webhook
  events (including unmatched, mismatched and refused ones) and grace/suspension dates, and a
  platform list of accounts in `grace` or `billing_suspended` with overdue totals per currency.
- **FR-028**: Hotel users MUST never see provider names, provider fees, or webhook payloads.

### Key Entities *(include if feature involves data)*

- **Payment**: one confirmed payment of one order; method, provider, reference, amount, currency,
  received date, actor; never edited.
- **Payment attempt**: one gateway checkout or charge for an order, with status and failure
  reason; links to the payment it produced.
- **Payment method**: the account's saved method as the provider describes it (masked
  description, provider token reference); one active per account.
- **Gateway event**: a verified provider event, unique by provider and event id; its type,
  matched order or payment, processing status (`received`, then `processed`, `unmatched`, `mismatch`, `ignored`
  or `failed`), received and processed times.
- **Subscription (extended)**: gains grace start, grace end, billing-suspended-since and
  billing-suspension-end dates.
- **Order (extended)**: gains an overdue date.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: An owner can go from "unpaid order" to "paid and service active" with no super
  admin involvement, in under 3 minutes of their own time, once a provider is bound. Checked
  when a real driver is added; in MVP the fake driver proves the flow needs no super admin.
- **SC-002**: Replaying any gateway event any number of times produces exactly one payment and
  one set of effects (verified by tests over every event type).
- **SC-003**: 100 % of accounts whose overdue orders are all paid are back to `active` within the
  same request or event processing — no manual lift needed.
- **SC-004**: An account is never moved to `billing_suspended` before its grace end, and never
  stays in `grace` more than one scheduler run after its grace end.
- **SC-005**: A billing suspension never changes a manual suspension and vice versa (verified by
  tests in both directions).
- **SC-006**: Every account in `grace` gets its start notice and each reminder exactly once.
- **SC-007**: Switching providers needs no change outside the provider's adapter and
  configuration (verified by the fake driver and the "none" driver running the same tests).

## Assumptions

- No real provider is chosen yet (D26); payment collection in MVP stays manual, and the gateway
  path is proven with the fake driver only.
- Payment window (7 days), grace length (14 days), suspension length (60 days) and reminder
  days (7, 1) are config, like the trial length (D28, D29).
- `billing_suspended` behaves exactly as the other read-only state (`expired`) for writes and AI;
  logins and reads keep working, unlike a manual suspension, which refuses login.
- Only platform orders can make an account overdue; a top-up order never does.
- Trial and expired accounts never enter `grace`; their unpaid first order only delays activation
  (spec 034).
- The platform does not issue tax invoices in MVP; the order is the billing record and the
  provider's receipt is linked when there is one (Egyptian e-invoicing is post-MVP).
- Refunds and disputes are recorded and handled by a super admin by hand (an adjustment order or
  a manual suspension); no automatic state change.
- Billing is not part of the staff-role permissions: viewing is for admins of the account, paying for
  the owner only (D30), like the rest of billing.
- No production data exists yet, so no backfill of payment records for orders already marked
  paid is required.
