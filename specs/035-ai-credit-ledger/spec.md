# Feature Specification: AI Credit Ledger & Enforcement

**Feature Branch**: `035-ai-credit-ledger`

**Created**: 2026-12-02

**Status**: Draft

**Input**: User description: "SPEC-111 AI Credit Ledger & Enforcement (master plan v1.1, Phase 15, decisions D20, D21, D23, D24, D25, D27, D30, D32). Build the account's AI credit balance as an append-only ledger. Grants come from the trial (TrialStarted), each paid period (SubscriptionPeriodStarted), upgrades (SubscriptionUpgraded), purchased top-up packs, a one-time onboarding allowance per hotel for knowledge processing, and super-admin manual adjustments. Debits come from metered AI actions, priced by the credit rates in the subscription snapshot. Plan credits expire at period end, top-ups and upgrade credits after 12 months; plan credits are spent first. One pool per account. At 0 credits optional AI stops (insights, admin advisor, recommendation generation, proactive messages) through a new AiRefusedException child; guest replies get a fixed message and escalate to staff with no AI call; non-AI work is never blocked. Admins are warned at 80 % and 100 %. Hotels see usage in credits only. The balance can be rebuilt from the ledger, and meter events, ledger debits and AI usage logs are reconciled. Out of scope: payment gateway, grace and billing suspension (SPEC-112)."

## Clarifications

### Session 2026-12-02

- Q: What happens to the shortfall when the final running action costs more than the remaining balance? → A: The balance goes negative; the next grant repays the negative amount first, so every credit used is paid for.
- Q: Does knowledge indexing stop at 0 credits once the onboarding allowance is used up? → A: Yes. It is optional AI: the document is not indexed and shows an "out of credits" failure; documents already indexed keep answering.
- Q: Which sent WhatsApp messages also take the `whatsapp_outbound` rate? → A: Only messages the hotel starts (proactive messages, future templates). A reply inside a conversation the guest started pays only its AI action's rate.
- Q: How often does a guest get the fixed out-of-credits reply? → A: Once per guest per 24 hours, like the suspended-hotel reply. Later messages in that window are stored and added to the guest's open escalation without a repeat reply.
- Q: Who gets the 80 % and 100 % notices, and how? → A: The account owner and every admin of the account's hotels, by email and in-app. In-app notifications do not exist yet; this spec adds a minimal per-user list (read, mark as read) that later notices can reuse.
- Q: Can an owner buy a top-up during the trial? → A: No. Top-ups need an active subscription; a trial owner is pointed to choosing a plan.
- Q: What happens to unspent trial credits when a trial converts early? → A: They expire when the plan activates (the trial ends then); the first period's plan grant replaces them.
- Q: Does the onboarding allowance expire? → A: Yes, 12 months after the hotel is created, like top-ups.
- Q: What does an admin who belongs to only some of the account's hotels see? → A: The account's total balance and grants, plus per-hotel usage, debit lines and onboarding allowances only for hotels they can reach. The owner sees every hotel.

## Scope

Spec 034 decides **what is sold**: plans, credit rates, top-up packs, subscriptions and the
credit figure each trial, period and upgrade carries. This spec makes those figures **real**:
it keeps each account's credit balance, spends it on AI work, and stops optional AI when it
runs out.

| In this spec | Elsewhere |
| --- | --- |
| The credit ledger: grants, debits, expiries, adjustments | Plans, credit rates, top-up packs as catalogue entries — **spec 034** |
| Granting the trial, period and upgrade credits that spec 034 announces | Subscription states, periods, orders for plans — **spec 034** |
| Buying a top-up pack (an order) and granting it once paid | Collecting payment, gateway, grace, billing suspension — **SPEC-112** |
| The one-time onboarding allowance per hotel (D27) | Per-hotel credit caps — post-MVP (D25) |
| Debiting each metered AI action at the account's credit rates | The daily spend ceiling — unchanged, a separate abuse stop (D21) |
| Refusing optional AI at 0 credits; the guest fallback and escalation | Read-only accounts — already stop AI (spec 034) |
| 80 % / 100 % notices by email and in-app; a minimal in-app notification list per user |
| Balance, history and usage-in-credits screens | Provider cost in USD — super-admin margin only (D32) |
| Reconciliation of meter events, ledger debits and AI usage logs | |

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Credits are granted and spent (Priority: P1)

When an account starts its trial, starts a paid period, or upgrades, the credits that
spec 034 announces are added to the account's balance with their expiry. Each AI action the
account's hotels run afterwards (a guest reply, a recommendation, an insight run, …) takes
the number of credits its rate says from that balance. Every grant and every debit is a
ledger entry that is never edited.

**Why this priority**: Without this, credits are only figures on a plan, and nothing that
is sold is actually measured.

**Independent Test**: Start a trial with 200 credits, run one guest reply (rate 1) and one
recommendation generation (rate 2), and read the balance: 197, with three ledger entries
(one grant, two debits) that add up to it.

**Acceptance Scenarios**:

1. **Given** a new account, **When** its trial starts, **Then** a trial grant equal to the trial credit allowance is recorded, valid until the trial ends.
2. **Given** an active subscription, **When** a period starts (activation or renewal), **Then** a plan grant equal to the period's included credits is recorded, valid until the period ends.
3. **Given** an upgrade, **When** spec 034 announces the added credits, **Then** an upgrade grant of that number is recorded, valid for 12 months from the upgrade.
4. **Given** a balance, **When** a hotel of the account completes an AI action that is metered as a cost driver, **Then** a debit of the action's credit rate (from the subscription's snapshot) times the metered quantity is recorded against the account.
5. **Given** the same metered action is reported twice (a retry, a duplicate event), **When** debits are recorded, **Then** the action is debited once.
6. **Given** an AI action whose rate is 0, **When** it completes, **Then** no credits are taken (a zero debit may be recorded for traceability but never changes the balance).
7. **Given** any account, **When** its balance is rebuilt from its ledger entries alone, **Then** it equals the balance the system reports.

---

### User Story 2 - Optional AI stops at 0; guests are never left silent (Priority: P1)

When an account has no credits left, optional AI stops for all its hotels: insight runs, the
admin advisor, recommendation generation, proactive messages and guest memory extraction are
refused with a clear "out of AI credits" message. A guest who writes to the hotel still gets
a reply: a fixed message, with no AI call, and the conversation is escalated to staff.
Knowledge indexing of new or changed documents stops too, once the hotel's onboarding
allowance is used up; documents already indexed keep answering guests. Everything that is not AI (reservations, stays, check-in and out, bookings, tasks, rooms,
housekeeping, imports) keeps working.

**Why this priority**: This is what makes credits a limit rather than a report, and the
guest fallback protects the hotel's reputation when the limit is hit.

**Independent Test**: Bring an account to 0 credits; ask the admin advisor (refused, with
the out-of-credits message), send a guest WhatsApp message (fixed reply, escalation
created, no AI call logged), and create a reservation (succeeds).

**Acceptance Scenarios**:

1. **Given** an account with 0 credits, **When** any optional AI action is started, **Then** it is refused before any provider call, the refused run is recorded with the reason `credits_exhausted`, and the user sees a message that names credits, never cost.
2. **Given** an account with 0 credits, **When** a guest sends a message, **Then** the guest receives the fixed out-of-credits reply (at most once per guest per 24 hours), the conversation is escalated to staff (one open escalation per guest; later messages are added to it), and no AI call is made or debited.
3. **Given** an account with 0 credits, **When** staff perform any non-AI action, **Then** it succeeds exactly as it would with credits.
4. **Given** an AI action already running when the balance reaches 0, **When** it completes, **Then** it finishes and is debited in full, and the next action is refused.
5. **Given** an account at 0 credits or below, **When** credits are granted (top-up, new period, manual adjustment), **Then** the grant first repays any negative balance, and optional AI works again on the next action once the balance is above 0, with no manual step.
6. **Given** a scheduled AI job (insights, proactive messages, memory extraction) for an account with 0 credits, **When** it runs, **Then** it ends quietly, records the refusal, and is not retried until the next schedule.
7. **Given** a hotel with no onboarding allowance left and an account at 0 credits, **When** a document is uploaded or reindexed, **Then** it is not indexed and shows an "out of credits" failure; once credits are back, an admin reindexes it.

---

### User Story 3 - Credits expire and are spent in the right order (Priority: P2)

Plan credits last until their period ends; whatever is left then expires. Top-up and upgrade
credits last 12 months. A debit spends plan credits first, then the other credits, soonest
expiry first, so the account never loses credits it could have used.

**Why this priority**: The order and expiry decide how much a customer gets for what they
paid (D24); getting it wrong is either a giveaway or a complaint.

**Independent Test**: Grant 100 plan credits (period ends in 10 days) and a 500-credit
top-up; spend 120; check that plan credits are at 0 and the top-up holds 480. At period end,
check that no plan credits remain and an expiry entry exists only for what was unspent.

**Acceptance Scenarios**:

1. **Given** plan credits and top-up credits, **When** a debit is recorded, **Then** plan credits of the current period are spent first, then other grants in order of soonest expiry.
2. **Given** a grant reaches its expiry with credits left, **When** the expiry passes, **Then** an expiry entry removes exactly the unspent remainder of that grant, and the balance drops by that amount.
3. **Given** a renewal, **When** the new period's grant is recorded, **Then** unspent plan credits of the old period expire and do not carry over; top-up and upgrade credits are untouched.
4. **Given** a trial that converts to a plan (at activation, even before day 14) or expires, **When** the trial ends, **Then** unspent trial credits expire at that moment.
5. **Given** a downgrade at renewal, **When** the new period starts, **Then** credits already in the balance (top-ups, upgrade credits) are kept.

---

### User Story 4 - Admins see their balance and usage in credits (Priority: P2)

Admins of an account see the current balance, how it splits between plan credits and
top-ups with their expiry dates, a history of grants and debits, and usage by AI action and
by hotel for the current and past periods, all in credits. They never see provider cost or
exchange rates.

**Why this priority**: Customers need to understand what they are spending before they are
asked to buy more.

**Independent Test**: For an account with usage in two hotels, read the balance and the
usage report as an admin: totals in credits per action and per hotel add up to the period's
debits, and no cost or currency figure for AI appears.

**Acceptance Scenarios**:

1. **Given** an admin of an account, **When** they read the balance, **Then** they see the total, the remaining plan credits and their expiry, each remaining top-up or upgrade grant and its expiry, and the credits used this period.
2. **Given** an admin, **When** they read the credit history, **Then** they see the account's grants and expiries, and the debits of hotels they can reach (kind, credits, the action or source, the hotel, when), filterable and paginated, and nothing from another account.
3. **Given** an admin, **When** they read usage for a period, **Then** they see credits used per AI action and per hotel for the hotels they can reach; for the owner, who reaches every hotel, these add up to the period's debits.
4. **Given** an admin who belongs to hotel A but not hotel B of the same account, **When** they read the balance, history or usage, **Then** they see the account's total balance but no usage, debit line or onboarding allowance of hotel B.
5. **Given** an employee, **When** they read the balance, history or usage, **Then** they are refused; credit screens are admin-only, like usage today.
6. **Given** any hotel-facing credit screen, **When** it is shown, **Then** it contains no provider cost, USD figure or exchange rate.

---

### User Story 5 - Admins are warned before credits run out (Priority: P2)

When an account has used 80 % of its credits, and again when it reaches 0, its admins are
notified once, so the owner can buy a top-up or upgrade before optional AI stops.

**Why this priority**: A silent stop feels like a bug; a warning turns it into a sale.

**Independent Test**: Grant 100 credits, spend 80, check that the account's admins got one
80 % notice; spend 20 more, check for one 100 % notice; spend nothing more and check no
repeat is sent.

**Acceptance Scenarios**:

1. **Given** an account, **When** its credits used reach 80 % of the credits available to it this period (balance at period start plus grants since), **Then** the owner and each admin of the account receive one 80 % notice, by email and in-app.
2. **Given** an account, **When** its balance reaches 0, **Then** the owner and each admin receive one 100 % notice, by email and in-app, saying optional AI has stopped and guest replies are being escalated.
3. **Given** a notice already sent for a threshold, **When** further debits happen in the same period, **Then** it is not sent again, unless a grant has lifted the account back above the threshold since.
4. **Given** a new period, **When** it starts, **Then** both thresholds are armed again.

---

### User Story 6 - The owner buys a top-up pack (Priority: P2)

The account owner picks a published top-up pack. An order for the pack is created; when the
order is paid, the pack's credits are added to the balance, valid for 12 months. Until a
gateway exists (SPEC-112), a super admin records the payment by hand, as for plan orders.

**Why this priority**: Top-ups are the only way back from 0 before renewal without changing
plan.

**Independent Test**: As the owner, buy a 500-credit pack; check that an order exists and
the balance is unchanged; record the payment as a super admin; check a 500-credit top-up
grant valid for 12 months.

**Acceptance Scenarios**:

1. **Given** the owner of an account with an active subscription, **When** they buy a published top-up pack, **Then** an order for the pack's price (net plus VAT, in the pack's currency) is created, and no credits are granted yet.
2. **Given** a top-up order, **When** it is confirmed paid, **Then** a top-up grant of the pack's credits is recorded once, valid for the pack's validity (12 months) from payment.
3. **Given** a top-up order confirmed paid twice, **When** the second confirmation arrives, **Then** no second grant is recorded.
4. **Given** an admin who is not the owner, or an employee, **When** they try to buy a top-up, **Then** they are refused (D30).
5. **Given** an account in trial or read-only (expired), **When** the owner tries to buy a top-up, **Then** it is refused with a "choose a plan" message; top-ups add to a plan, they do not replace one.
6. **Given** a top-up order that is voided before payment, **When** it is voided, **Then** no credits are granted.

---

### User Story 7 - New hotels get an onboarding allowance (Priority: P3)

Each new hotel gets a one-time allowance for knowledge-base processing (indexing documents
and reading pages), so uploading the hotel's documents during setup does not spend the
plan's credits. Knowledge processing spends this allowance first; once it is used up,
knowledge processing spends the account's normal credits.

**Why this priority**: Setup is when a hotel loads most of its documents; charging for it
discourages the setup that makes the AI useful (D27).

**Independent Test**: Create a hotel, index a document costing 30 credits at the account's
rates: the hotel's onboarding allowance drops by 30 and the account's balance is unchanged.

**Acceptance Scenarios**:

1. **Given** a hotel is created, **When** creation succeeds, **Then** a one-time onboarding grant of the configured size is recorded for that hotel, usable only for knowledge processing, and expiring 12 months after creation.
2. **Given** a hotel with onboarding allowance left, **When** it runs knowledge processing, **Then** the debit comes from the onboarding allowance first, and only the remainder from the account's credits.
3. **Given** a hotel with onboarding allowance left, **When** it runs any other AI action, **Then** the onboarding allowance is not used.
4. **Given** a hotel that is deleted and a new one created, **When** the new hotel is created, **Then** it receives its own allowance, and the deleted hotel's unused allowance is not moved to the account.
5. **Given** the onboarding allowance, **When** it is shown in the balance, **Then** it is shown per hotel and separately from the account's credits.

---

### User Story 8 - A super admin adjusts and audits credits (Priority: P3)

A super admin can add or remove credits for an account with a reason (a goodwill gesture, a
correction), see any account's ledger and balance, and run a reconciliation that compares
metered AI actions, ledger debits and AI usage logs, listing any action that is in one and
not the others.

**Why this priority**: Support and finance need a way to fix mistakes without editing the
ledger, and evidence that the ledger matches usage.

**Independent Test**: As a super admin, add 100 credits with a reason and remove 30 with a
reason; both appear in the account's history with the super admin as actor. Drop one
metered event on purpose; the reconciliation lists that action as missing from the ledger.

**Acceptance Scenarios**:

1. **Given** a super admin, **When** they add credits to an account with a reason and an optional expiry, **Then** an adjustment grant is recorded with the super admin as actor (expiry defaults to 12 months).
2. **Given** a super admin, **When** they remove credits with a reason, **Then** an adjustment debit is recorded; it cannot take the balance below zero.
3. **Given** an adjustment, **When** it is recorded, **Then** it is written to the event log; existing ledger entries are never changed or deleted.
4. **Given** a super admin, **When** they run reconciliation for an account and a date range, **Then** they see, per AI action, the metered quantity, the debited credits expected from it, the credits actually debited, and the AI usage logs, with every mismatch listed.
5. **Given** a hotel admin, **When** they try to adjust credits or run reconciliation, **Then** they are refused.
6. **Given** an impersonation session, **When** the super admin tries to adjust credits through the hotel routes, **Then** it is refused like any other write during a session.

---

### Edge Cases

- **Debit larger than the balance**: an action already running when the balance hits 0 finishes (D21) and is debited in full; the balance goes negative, and the next grant repays it before anything else.
- **Grant expiring while the balance is negative**: repayment is taken from the next grant when it arrives, so an expiring grant never holds a debt.
- **Knowledge processing at 0 credits and no onboarding allowance left**: optional AI; the document fails with an "out of credits" reason, like the existing usage-limit and inactive-subscription failures. A guest's knowledge search inside a reply is not indexing and is not stopped by this rule.
- **Embedding a guest's query during a guest reply**: it is part of the guest reply and is debited at the guest reply's rate, not separately as knowledge processing.
- **Meter event dropped** (`safely()` swallowed an error): no debit is recorded; reconciliation shows it as a mismatch. The ledger is never written from AI usage logs.
- **Rates change in the catalogue**: an account keeps debiting at its subscription's snapshot rates until its subscription moves to the new version (spec 034).
- **Action metered with no subscription** (a legacy account without one): debited at the current published credit-rate version; if none is published, no debit is written and reconciliation lists the action as unpriced.
- **Two AI actions finish at the same moment for an account with 1 credit**: both finish and are debited (same rule as a running action); the next is refused. The balance check before an action is not a reservation.
- **Expiry and debit at the same instant**: the debit is applied first if it happened before the expiry time, otherwise after; the result is the same whether the expiry job runs late or on time.
- **Account with several hotels**: all hotels share one balance (D25); debits record which hotel spent them.
- **Hotel moved between accounts or deleted**: its past debits stay on the account that was charged; its unused onboarding allowance expires.
- **Read-only account**: AI is already stopped by spec 034; credits stay in the ledger and expire on their own schedule; a refusal there records `subscription_inactive`, not `credits_exhausted`.
- **Daily spend ceiling reached with credits left**: refused as today (`AiSpendCeiling`), independent of credits.
- **Outbound WhatsApp messages** (D23): only messages the hotel starts (proactive messages, future templates) are debited at the `whatsapp_outbound` rate, on top of any AI rate. Replies to a guest, including the fixed out-of-credits reply, never take it.
- **Trial converted mid-trial**: the trial ends when the plan activates (first order paid), not when the plan is chosen; unspent trial credits expire at activation, and the first period's plan grant takes over.

## Requirements *(mandatory)*

### Functional Requirements

**Ledger**

- **FR-001**: Each account MUST have one credit ledger. An entry has a kind (grant, debit, expiry, repayment of a negative balance, adjustment grant, adjustment debit), a number of credits, the source (trial, plan period, upgrade, top-up, onboarding, manual, or the AI action debited), the hotel where relevant, the grant it draws from or expires, an expiry date for grants, the actor, and when it happened.
- **FR-002**: Ledger entries MUST NOT be edited or deleted. Corrections are new entries.
- **FR-003**: The balance MUST be derivable from the ledger entries alone; any stored balance is a cache that a rebuild reproduces exactly.
- **FR-004**: Every grant MUST be recorded at most once per source (one trial grant per trial, one plan grant per period, one upgrade grant per upgrade, one top-up grant per paid order, one onboarding grant per hotel), however many times its event arrives.

**Grants**

- **FR-005**: The trial grant MUST equal the trial's credit allowance and expire at trial end, or at plan activation if that comes first.
- **FR-006**: A plan grant MUST equal the period's included credits (including custom terms) and expire at period end.
- **FR-007**: An upgrade grant MUST equal the credits spec 034 announces for the upgrade and expire 12 months after the upgrade.
- **FR-008**: A top-up grant MUST equal the pack's credits and expire the pack's validity (12 months) after payment.
- **FR-009**: Each new hotel MUST receive one onboarding grant of a configurable size, usable only for knowledge processing (document indexing and knowledge pages read) of that hotel, expiring 12 months after the hotel is created.
- **FR-010**: A super admin MUST be able to grant or remove credits for an account with a mandatory reason; removal MUST NOT take the balance below zero.

**Debits**

- **FR-011**: Every AI action metered as a cost driver, and every WhatsApp message the hotel starts (proactive messages, future templates; not replies to a guest), MUST be debited at the account's credit rate for it times the metered quantity.
- **FR-012**: The rates used MUST be the ones in the account's subscription snapshot (spec 034 FR-027).
- **FR-013**: Each metered action MUST be debited exactly once; a duplicate report of the same action MUST NOT debit again.
- **FR-014a**: A debit MUST be recorded in full even when it exceeds the balance; the balance MAY go negative only this way. The next grant MUST repay the negative amount first, through a ledger entry linking the repayment to the grant.
- **FR-014**: Debits MUST spend the hotel's onboarding allowance first for knowledge processing; then the current plan grant; then other grants in order of soonest expiry.
- **FR-015**: A debit MUST record which hotel spent it and which AI action it was.
- **FR-016**: Unspent credits of a grant MUST expire at its expiry through an expiry entry for exactly the unspent remainder.

**Enforcement**

- **FR-017**: Before an optional AI action starts, the system MUST check the account's balance and refuse it at 0 credits, before any provider call, with the reason `credits_exhausted`. Optional AI: insight runs, the admin advisor, recommendation generation, guest memory extraction, and knowledge indexing once the hotel's onboarding allowance is used up. Proactive messages make no AI call when sent, so at 0 they are not sent (skipped with the reason `credits_exhausted`). The check refuses at a balance of 0 or below.
- **FR-018**: The credit check MUST live in the same place every AI call already passes through for the spend ceiling and read-only accounts, so a new AI feature is covered without a change at its call site. It is separate from `Permission`: a role never grants credits.
- **FR-019**: At 0 credits a guest message MUST get no AI call. The guest MUST receive a fixed, translatable out-of-credits reply at most once per 24 hours; every message MUST be stored and escalated to staff through the existing escalation path (one open escalation per guest, later messages appended). The reply is not debited.
- **FR-020**: Non-AI work MUST never be blocked by credits. The list of entry points that must work at 0 credits (reservations, stays, check-in, check-out, bookings, tasks, rooms, housekeeping, imports, exports, the guest's inbound message being stored) MUST be covered by an automated test that fails by name for any of them refused.
- **FR-021**: An AI action already running when the balance reaches 0 MUST finish and be debited.
- **FR-022**: A refusal for credits MUST be recorded on the refused AI run, like the other refusal reasons, and MUST NOT be retried by queued jobs.
- **FR-023**: Refusal messages to hotel users MUST name credits and how to get more, never cost.

**Notices**

- **FR-024**: The account owner and every admin of the account's hotels MUST be notified, by email and in-app, once when credits used in the period reach 80 % of credits available in it, and once when the balance reaches 0 or below. Thresholds re-arm at each period start and after a grant lifts the account back above them.

- **FR-024a**: Each user MUST have an in-app notification list: newest first, paginated, with an unread count, and the ability to mark one or all as read. A user sees only their own notifications. Credit notices are its first use; other notices may be added later without changing it.
- **FR-024b**: A notice MUST be recorded once per recipient even if email delivery fails; an email failure never blocks the in-app notice or the debit that triggered it.

**Top-ups**

- **FR-025**: The account owner MUST be able to buy a published top-up pack only while the subscription is active (not in trial, not read-only; whether `grace` allows it is decided in SPEC-112); this creates an order (net plus VAT, in the pack's currency) and grants nothing until it is paid.
- **FR-026**: Confirming a top-up order paid (by hand by a super admin until SPEC-112) MUST grant its credits once.
- **FR-027**: Only the owner may buy top-ups; other admins and employees are refused (D30).

**Visibility**

- **FR-028**: Admins MUST be able to read the account's balance (total, plan credits and expiry, other grants and expiry, credits used this period), its ledger history (filterable, paginated) and usage in credits per AI action and per hotel for a period. Account-level figures (total, grants, expiries) are shown to every admin; per-hotel figures (usage, debit lines, onboarding allowance) only for hotels the admin can reach. The owner reaches every hotel of the account.
- **FR-029**: Hotel-facing credit screens MUST contain no provider cost, USD figure or exchange rate (D32). Credit screens are admin-only and not part of the staff `Permission` enum (like usage today).
- **FR-030**: A super admin MUST be able to read any account's balance and ledger, and list accounts by balance (for example, those at 0 or below 20 %).
- **FR-031**: A super admin MUST be able to run a reconciliation for an account and a date range comparing metered quantities, expected debits, actual debits and AI usage logs per AI action, listing every mismatch.

**Isolation and audit**

- **FR-032**: No account or hotel MUST be able to see another account's ledger, balance or usage.
- **FR-033**: Manual adjustments and top-up purchases MUST be written to the event log with their actor; during an impersonation session they are refused like any other write.

### Key Entities *(include if feature involves data)*

- **Credit ledger entry**: one grant, debit, expiry, repayment or adjustment (grant or debit) for an account; immutable; carries credits, kind, source, hotel, grant link, expiry and actor.
- **Credit grant**: a ledger entry that adds credits with a source (trial, plan period, upgrade, top-up, onboarding, manual) and an expiry; its remaining credits are derived from the debits and expiry drawn from it.
- **Account balance**: the sum of an account's ledger entries, split by grant; a rebuildable cache.
- **Onboarding allowance**: a grant scoped to one hotel and to knowledge processing only; expires 12 months after the hotel is created.
- **Top-up order**: an order (spec 034) of a new kind, for one top-up pack; its payment triggers the top-up grant.
- **Credit notice**: a record that a threshold notice (80 %, 100 %) was sent for an account in a period.
- **In-app notification**: one message for one user (kind, title, body, link data, read time); the user's own list only.
- **Reconciliation result**: per AI action and date range, metered quantity, expected and actual debits, usage logs, and mismatches; computed on request, not stored.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: For every account, the balance rebuilt from its ledger equals the reported balance (verified by an automated check over all accounts).
- **SC-002**: 100 % of AI actions metered as cost drivers in a test period have exactly one matching debit; reconciliation over that period reports zero mismatches.
- **SC-003**: At 0 credits, 100 % of optional AI entry points are refused before any provider call (zero provider calls recorded), and 100 % of non-AI entry points in the never-blocked list succeed.
- **SC-004**: At 0 credits, every guest message reaches staff through an escalation, and the guest's first message in any 24 hours receives the fixed reply in the same processing run as the message (no extra wait or retry).
- **SC-005**: The owner and each admin receive exactly one notice per threshold per period (one email and one in-app entry) in a scenario that crosses both thresholds.
- **SC-006**: No hotel-facing response contains a provider cost, USD amount or exchange rate (verified by an automated check over the credit endpoints).
- **SC-007**: Once a top-up payment is recorded, the very next optional AI action of the account succeeds, with no manual step.

## Assumptions

- Spec 034 is on main: its `TrialStarted`, `SubscriptionPeriodStarted` and `SubscriptionUpgraded` events, credit-rate versions, top-up packs, orders and `SubscriptionPayments::confirmPaid` are the inputs this spec uses.
- Metering stays the source of usage: debits are derived from meter events, never from AI usage logs or provider cost. Meter events keep no price and no subscription id (plan Phase 15).
- "Optional AI" is the D21 list plus guest memory extraction, which is background work with no user waiting, and knowledge indexing (clarified 2026-12-02).
- A document refused for credits is not reindexed automatically; an admin reindexes it once credits are back (the existing reindex action).
- The onboarding allowance size is config, not catalogue data; default 500 credits per hotel.
- Email uses the existing mail channel (as the trial-ending notice does); the in-app list is new in this spec. Exact wording is set in planning.
- Credit screens are admin-only, like `/usage` today, so no new `Permission` cases are added.
- No production data exists yet, so existing accounts need no backfill; a freshly migrated database is acceptable.
- Payment for top-ups is recorded by hand by a super admin until SPEC-112 adds a gateway.
