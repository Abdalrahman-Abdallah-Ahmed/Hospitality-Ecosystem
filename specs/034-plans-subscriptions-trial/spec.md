# Feature Specification: Plans, Subscriptions & Trial

**Feature Branch**: `034-plans-subscriptions-trial`

**Created**: 2026-11-28

**Status**: Draft

**Input**: User description: "SPEC-110 Plans, Subscriptions & Trial (master plan v1.1, Phase 15, decisions D19–D31). Build the plan catalogue and the account subscription lifecycle. A plan has two parts (D19): a platform fee charged per hotel and priced by room-count band (D22, never per user; bands and prices are data), and a monthly allowance of AI credits included in the plan. Credit rates are a fixed number of credits per AI action (D20), versioned; a subscription stores a snapshot of the plan, bands and credit rates it was sold, so catalogue edits only affect new subscriptions. One subscription per account (HotelGroup); its billing period follows the subscription's own start date, not the calendar month (D31). States: trial, active, grace, billing-suspended, cancelled, expired. New accounts from /register start a 14-day trial with no card and a small credit allowance (D28); at the end the account picks a plan or is restricted to read-only. The account owner chooses or changes the plan self-serve; a super admin can assign or override a plan and set custom deals; other admins can view the plan but not change it (D30). Upgrades apply immediately with a prorated platform charge and the credit difference; downgrades apply at renewal (D31). Top-up packs exist in the catalogue (purchase and the ledger belong to SPEC-111; payment collection and billing suspension belong to SPEC-112, which uses a provider-agnostic gateway contract, D26). Hotel room counts become a billable seat that must be recounted like the other seats. contract_value_monthly is to be replaced by subscription revenue in margin reports. Out of scope here: credit debits and enforcement (SPEC-111), gateway and grace/suspension mechanics (SPEC-112)."

## Clarifications

### Session 2026-11-28

- Q: On a mid-period upgrade, how many extra AI credits does the account get? → A: Credits are a balance. An upgrade adds the difference in included credits to the account's credit balance, in full; it is not a prorated or replaced allowance. The platform fee difference is still prorated.
- Q: When do credits added by an upgrade expire? → A: 12 months after the upgrade, like top-up packs; they do not reset at period end.
- Q: What currency are plans and top-ups priced in? → A: Start with EGP. Each plan and top-up pack carries a currency so another can be added later; the first catalogue is EGP only.
- Q: How do hotels see AI usage? → A: As AI credits used, not provider cost, which keeps it simple for the customer. (Credit usage reporting is built in SPEC-111; provider cost in USD stays for super-admin margin only.)
- Q: Can plans differ by features? → A: No. Every plan includes every feature; plans differ only by platform fee bands and included credits.
- Q: When does a chosen plan become active? → A: Only after the first period is paid. Choosing a plan creates a pending choice and its first order; the trial keeps running (or the account stays read-only) until payment is confirmed. Renewals and upgrades of an already-paying account apply at once and rely on the grace period (SPEC-112).
- Q: How many hotels may a trial account have? → A: One. Adding a second hotel during the trial is refused with a "choose a plan" message; a super admin can raise the limit for one account.
- Q: Do EGP prices include VAT? → A: No. Catalogue prices are net. Each order adds a VAT line at a configurable rate (14 % by default), giving net, VAT and total.

### Session 2026-12-01

- Q: Can an owner change plan self-serve while their account has super-admin custom terms? → A: No. While custom terms apply, self-serve plan changes and scheduled downgrades are refused with a "contact us" message; the owner can still view the plan, cancel, and buy top-ups. Only a super admin changes a custom deal.
- Q: What is the billing record called? → A: An **order** (formerly referred to as "amount due"), with **order lines**, following the usual orders convention. Tables `orders` and `order_lines`.

## Scope

This spec covers **what is sold and to whom**: the catalogue, each account's
subscription, its periods, the trial, plan changes, and the amounts each period is due.

| In this spec | Elsewhere |
| --- | --- |
| Plans, plan versions, room-count bands, credit rates, top-up packs (as catalogue entries) | Spending credits, balance, top-up purchase, 0-credit behaviour — **SPEC-111** |
| One subscription per account, its states and periods | Collecting payment, gateway, grace timing, billing suspension and its lift — **SPEC-112** |
| The order for each period and for each upgrade | |
| The credit allowance each period and the trial carry (as a figure SPEC-111 grants) | |
| Trial on registration, read-only after an unconverted trial | |
| Owner self-serve plan changes; super-admin assignment, overrides and custom deals | |
| Room count per hotel as a billable seat; margin reports read subscription revenue | |

## User Scenarios & Testing *(mandatory)*

### User Story 1 - A new account starts on a trial (Priority: P1)

A hotel owner registers. Without entering a card, their account starts a 14-day trial with
a small AI credit allowance. The owner sees the trial's end date and remaining days, and the
whole product works during the trial.

**Why this priority**: Registration is already open. Without a trial, every new account is
either free forever or blocked, and neither can be sold.

**Independent Test**: Register a new account, then read the account's subscription: it is
in trial, ends 14 days later, and carries the trial credit allowance.

**Acceptance Scenarios**:

1. **Given** a visitor registers, **When** registration succeeds, **Then** the new account has one subscription in state `trial`, starting now and ending after the configured trial length (14 days by default), with the configured trial credit allowance.
2. **Given** an account in trial, **When** the owner or another admin opens the plan screen, **Then** they see the trial end date, days remaining, and the plans they can choose.
3. **Given** an account in trial, **When** staff use any feature, **Then** nothing is refused because of the subscription.
4. **Given** a super admin creates an account, **When** they do not assign a plan, **Then** the account starts the same trial.
5. **Given** an account in trial with one hotel, **When** a second hotel is added (today only a super admin can add hotels), **Then** the request is refused with a trial-hotel-limit error that asks for a plan or a raised limit, and no hotel is created.
6. **Given** a super admin has raised one trial account's hotel limit to 3, **When** a second and third hotel are added, **Then** both are created; a fourth is refused.

---

### User Story 2 - The owner picks a plan (Priority: P1)

Before or after the trial ends, the account owner compares the published plans: each shows
its platform fee per hotel for each room-count band and its included monthly AI credits. The
owner picks one. The order for the first period is calculated from the account's hotels
and their room counts, and the choice waits for payment. Once the first payment is confirmed,
the subscription becomes active and the first period starts at that moment.

**Why this priority**: This is the sale. Everything else in Phase 15 depends on an account
holding a paid plan.

**Independent Test**: For an account with two hotels (12 and 45 rooms), the owner picks a
plan; a pending choice exists with an order equal to the fee for the first band plus
the fee for the second band, and the account is still in trial. After the payment is recorded,
the subscription is active and the period runs one month from that moment.

**Acceptance Scenarios**:

1. **Given** an account in trial, **When** the owner chooses a published plan, **Then** a pending plan choice is recorded with a snapshot of the plan version, its bands and its credit rates, and a first order is created; the subscription stays in `trial`.
1a. **Given** a pending plan choice, **When** its first order is confirmed paid, **Then** the subscription becomes `active`, its period starts at that moment and ends one billing period later, and the trial ends.
1b. **Given** a pending plan choice, **When** the owner chooses another plan before paying, **Then** the new choice replaces it and the earlier first order is voided by an adjustment entry.
1c. **Given** a trial ending while a plan choice is still unpaid, **When** the trial end passes, **Then** the subscription becomes `expired` (read-only), and the pending choice stays payable.
1d. **Given** a super admin assigns a plan, **When** they choose to activate it without payment (a manually invoiced deal), **Then** the subscription becomes `active` at once and the activation is recorded with the super admin as actor.
2. **Given** an account with hotels of 12 and 45 rooms and a plan with bands ≤ 30 and 31–100, **When** the first period starts, **Then** the order lists one line per hotel at its band's fee, and the total is their sum.
3. **Given** a subscription becomes active, **When** its period starts, **Then** the period's included credit allowance equals the plan's included credits, and the trial allowance stops applying.
4. **Given** an admin who is not the owner, **When** they try to choose or change a plan, **Then** the request is refused; if they reach every hotel of the account they can still view the plan, period, allowance and orders, otherwise viewing is refused too.
4a. **Given** an admin who reaches only some hotels of a multi-hotel account, **When** they request the subscription or an order, **Then** the request is refused, so they never see other hotels' names or room counts.
5. **Given** an employee, **When** they request any plan or subscription information, **Then** the request is refused, whatever their staff role grants.

---

### User Story 3 - An unconverted trial becomes read-only (Priority: P1)

A trial ends without a plan. The account moves to `expired` and becomes read-only: staff
can sign in, view and export their data, and the owner can pick a plan, but nothing can be
created or changed and AI services stop. Paying for a chosen plan restores full service at once.

**Why this priority**: Without it the trial never ends, so nobody has a reason to pay.

**Independent Test**: Move an account's trial end into the past and run the expiry; the
account is `expired`, a reservation create is refused with a clear subscription message,
a reservation list still works, and after the owner picks a plan and its payment is recorded
the create succeeds.

**Acceptance Scenarios**:

1. **Given** a trial whose end has passed and no plan chosen, **When** the expiry check runs, **Then** the subscription becomes `expired`.
2. **Given** an `expired` account, **When** staff create, update or delete any hotel record, **Then** the request is refused with a message that names the subscription as the reason and is distinguishable from a permission refusal.
3. **Given** an `expired` account, **When** staff list, view or export data, sign in or sign out, **Then** it works as before.
4. **Given** an `expired` account, **When** the owner chooses a plan, **Then** it stays `expired` until the first order is paid; at payment it becomes `active` with a new period starting then, and writes work again immediately.
5. **Given** an `expired` account, **When** a guest messages the hotel on WhatsApp, **Then** no AI reply is generated; the guest receives the fixed unavailable reply and the message is kept for staff to see later.
6. **Given** a trial with 3 days or 1 day left, **When** the daily check runs, **Then** the owner is notified once for each.

---

### User Story 4 - The owner upgrades or downgrades (Priority: P2)

The owner moves to a bigger plan mid-period. The change applies at once: the account owes
the prorated difference in platform fee for the rest of the period and receives the
difference in included credits. Moving to a smaller plan is scheduled for the next renewal;
until then nothing changes, and the owner can cancel the scheduled change.

**Why this priority**: Accounts grow; without upgrades they hit the credit limit and stop
using AI rather than paying more.

**Independent Test**: Halfway through a period, upgrade from a plan with fee 100 and 1,000
credits to one with fee 200 and 3,000 credits: an upgrade charge of 50 per hotel is due and
2,000 credits are added to the account's balance. Then schedule a
downgrade: the plan stays the same until renewal, and at renewal the smaller plan applies.

**Acceptance Scenarios**:

1. **Given** an active subscription, **When** the owner chooses a plan whose platform fee for the account is higher, **Then** the new plan applies immediately, the snapshot becomes the new plan version, an upgrade order is created for the remaining fraction of the period, and the full difference in included credits is added to the account's credit balance, valid for 12 months from the upgrade.
2. **Given** an active subscription, **When** the owner chooses a plan whose platform fee for the account is lower, **Then** the change is recorded as scheduled for the next renewal, and the current plan, allowance and amounts are unchanged.
3. **Given** a scheduled downgrade, **When** the owner cancels it before renewal, **Then** the renewal keeps the current plan.
4. **Given** a scheduled downgrade, **When** the period renews, **Then** the new period uses the smaller plan's current version.
5. **Given** an upgrade, **When** its period ends, **Then** the period end date is unchanged by the upgrade.

---

### User Story 5 - Renewal and the order each period (Priority: P2)

At the end of each period the subscription renews automatically: a new period starts, the
included credits for that period are set, and the order is calculated from the
account's hotels and their room counts at that moment.

**Why this priority**: Recurring revenue depends on renewal being automatic and the
amount being right.

**Independent Test**: Advance an active subscription past its period end; a new period of
the same length starts, and its order reflects a hotel added and a room count that
crossed a band during the previous period.

**Acceptance Scenarios**:

1. **Given** an active subscription whose period has ended, **When** renewal runs, **Then** a new period begins at the old period's end with the same length, and an order is created for it.
2. **Given** a hotel whose room count rose from 28 to 33 during the period, **When** the next period starts, **Then** that hotel is charged at the 31–100 band; the past period is not recalculated.
3. **Given** a hotel added to the account mid-period, **When** it is created, **Then** an order is created for that hotel's band, prorated for the rest of the current period.
4. **Given** a hotel removed mid-period, **When** the next period starts, **Then** it is not charged; no refund is created for the current period.
5. **Given** renewal runs twice for the same period, **When** the second run happens, **Then** no second period or order is created.
6. **Given** an order, **When** it is read, **Then** it shows each hotel, its room count, its band, the fee, any proration, the net subtotal, a VAT line with the rate used, and the total, in the plan's currency.

---

### User Story 6 - Cancelling (Priority: P3)

The owner cancels. The account keeps full service until the end of the paid period, then
becomes `expired` (read-only). Until then the owner can undo the cancellation.

**Why this priority**: Required for a fair sale, but rare at the start.

**Independent Test**: Cancel an active subscription; it is `cancelled` with service until
the period end; advance past the end and it is `expired`; resubscribing makes it `active`.

**Acceptance Scenarios**:

1. **Given** an active subscription, **When** the owner cancels, **Then** the state becomes `cancelled`, service continues until the period end, and no renewal will happen.
2. **Given** a cancelled subscription before its period end, **When** the owner resumes it, **Then** it returns to `active` and renews as normal.
3. **Given** a cancelled subscription whose period has ended, **When** the expiry check runs, **Then** it becomes `expired`.

---

### User Story 7 - Super admin manages the catalogue and custom deals (Priority: P2)

A super admin creates and edits plans, room-count bands, credit rates and top-up packs.
Editing a published plan creates a new version: existing subscriptions keep the version
they were sold. The super admin can assign any account a plan, change it immediately or at
renewal, extend a trial, and give an account custom terms (its own fees or credits) that
no other account sees.

**Why this priority**: The first sales will be negotiated by hand.

**Independent Test**: Change a plan's fee; an existing subscriber's next renewal still uses
the old fee, and a new subscriber gets the new fee. Give one account a custom fee; only
that account's amounts change.

**Acceptance Scenarios**:

1. **Given** a published plan with subscribers, **When** the super admin changes its fees, bands, included credits or credit rates, **Then** a new version is created, new subscriptions use it, and existing subscriptions keep their snapshot through every renewal.
2. **Given** existing subscribers on an old version, **When** the super admin explicitly moves them to the new version, **Then** the move takes effect at each subscription's next renewal and is recorded.
3. **Given** a plan, **When** the super admin retires it, **Then** it is no longer offered to new subscribers, and existing subscribers keep it.
4. **Given** an account, **When** the super admin sets custom terms (fee per band, included credits, or both), **Then** only that account's subscription uses them, and the terms are marked as custom wherever the subscription is shown to a super admin.
4a. **Given** an account with custom terms, **When** its owner tries to choose another plan or schedule a downgrade, **Then** the request is refused with a message to contact the platform; cancelling and viewing still work.
5. **Given** an account in trial, **When** the super admin extends the trial, **Then** the new end date applies and is recorded with the super admin as actor.
6. **Given** a super admin impersonating a hotel user, **When** they try to change the plan through the hotel routes, **Then** the request is refused; plan changes by a super admin go through the super-admin routes only.

---

### User Story 8 - Margin uses real subscription revenue (Priority: P3)

Super-admin AI cost and margin reports, and the cost-overrun alert, read revenue from the
account's subscription amounts instead of the hand-filled monthly contract value, which is
removed. Revenue is in the plan currency (EGP) and provider cost stays in USD, so margin
uses an exchange rate a super admin sets.

**Why this priority**: The hand-filled figure exists only because there were no
subscriptions; keeping two sources of revenue would make margin unreliable.

**Independent Test**: For an account whose current period is due 300, the margin report
shows revenue 300 for that period; an account in trial shows no margin rather than a guess.

**Acceptance Scenarios**:

1. **Given** an account with an active subscription, **When** a super admin reads its AI margin, **Then** revenue is the platform orders whose service time overlaps the requested range, apportioned by time, converted to USD with the exchange rate in effect at each amount's service start, and the report shows the revenue in its own currency, the rate used, and the converted figure.
4. **Given** no exchange rate is set for a period's currency, **When** margin is read, **Then** margin is null with the reason "no exchange rate", never a guess.
2. **Given** an account in trial or expired with no order, **When** margin is read, **Then** margin is null with a reason, never 0 or an estimate.
3. **Given** the hand-filled contract value, **When** this feature ships, **Then** it is no longer stored or accepted.

### Edge Cases

- **Trial account already holding two hotels** (created by a super admin before the trial limit applied, or after a raised limit was lowered): nothing is removed; only new hotels are refused.
- **Account with no hotels**: no platform fee is due; the subscription and credit allowance still exist.
- **Hotel with 0 rooms**: charged at the lowest band.
- **Room count exactly on a band boundary** (30 with bands ≤ 30 and 31–100): falls in the band that includes it; bands must not overlap or leave gaps, and the last band has no upper limit.
- **Plan changed twice in one period**: each upgrade creates its own prorated amount for the remaining fraction from its own moment; a later downgrade replaces any earlier scheduled one.
- **Upgrade then downgrade back in the same period**: the upgrade stands for the rest of the period; the downgrade waits for renewal (no refund).
- **Choosing a plan while `grace` or `billing_suspended`**: allowed for the owner; the outstanding amount is not waived (collection is SPEC-112).
- **Owner leaves the account or the account has no owner**: no self-serve change is possible; a super admin can still assign a plan.
- **Account suspended manually by a super admin**: the subscription keeps its own state; manual suspension is separate and is not lifted by any subscription change.
- **Periods that start on the 29th–31st**: a monthly period ends on the same day next month, or the month's last day when that day does not exist, and the following period keeps the original anchor day.
- **Clock jumps / missed scheduler runs**: renewal and expiry catch up on the next run and create each missed period once, in order.
- **Downgrade when fees depend on band**: "higher" or "lower" is decided by the account's total platform fee for the current period under each plan, not by the plan's name or order.

## Requirements *(mandatory)*

### Functional Requirements

**Catalogue**

- **FR-001**: The system MUST hold a catalogue of plans. Each plan has a name, a description, a billing period of one month, a currency, a set of room-count bands each with a platform fee per hotel, included AI credits per period, and a status (`draft`, `published`, `retired`).
- **FR-002**: Room-count bands within a plan MUST cover every room count from 0 upward with no gaps and no overlaps; the last band is open-ended.
- **FR-003**: The catalogue MUST hold credit rates: the number of credits each AI action costs, for each AI action that is metered as a cost driver today, plus outbound WhatsApp messages (D23). Each plan version references one credit-rate version.
- **FR-004**: The catalogue MUST hold top-up packs: a name, a number of credits, a price, a currency and a validity of 12 months (D24). Buying and spending them is out of scope (SPEC-111).
- **FR-005**: Editing a published plan's fees, bands, included credits or credit rates MUST create a new version; the old version stays readable and keeps serving its subscribers. Drafts may be edited in place.
- **FR-006**: Retiring a plan MUST stop it being offered to new subscriptions without changing existing ones.
- **FR-007**: Trial length (default 14 days), trial credit allowance, and trial notification days (default 3 and 1) MUST be configurable without a code change.
- **FR-008**: Only super admins MUST be able to create, edit, publish, retire or version catalogue entries. Account admins MUST see published, non-retired plans only.

**Subscriptions**

- **FR-009**: Every account MUST have exactly one current subscription. History of past periods and changes MUST be kept.
- **FR-010**: A subscription MUST store a snapshot of everything it was sold: plan version, bands and fees, included credits, credit-rate version, currency, and any custom terms. Later catalogue changes MUST NOT alter it, except when a super admin explicitly migrates it (applied at its next renewal).
- **FR-011**: A subscription MUST be in exactly one of: `trial`, `active`, `grace`, `billing_suspended`, `cancelled`, `expired`. This spec drives `trial → active` and `expired → active` (both only on a confirmed first payment, or a super admin's explicit activation), `trial → expired`, `active → cancelled`, `cancelled → active`, `cancelled → expired`, and renewal within `active`. `grace` and `billing_suspended` are defined here and entered and left only by SPEC-112.
- **FR-011a**: Choosing a plan from `trial` or `expired` MUST create a pending plan choice and its first order, and MUST NOT change service until that amount is confirmed paid (by SPEC-112, or recorded by a super admin). A new choice replaces an unpaid one and voids its order by an adjustment entry. Renewals and upgrades of an active subscription MUST NOT wait for payment.
- **FR-012**: A subscription's period MUST start at the moment it became active (or at the previous period's end) and last one month, anchored to that start day as described in Edge Cases; it MUST NOT follow the calendar month.
- **FR-013**: Registration MUST create the account's subscription in `trial`. An account created by a super admin MUST also start in `trial`; the super admin can then assign a plan, with or without waiting for payment.
- **FR-014**: When a trial ends without a plan, or a cancelled subscription reaches its period end, the subscription MUST become `expired`.
- **FR-015**: An `expired` account MUST be read-only: every create, update and delete on hotel routes is refused with a distinct subscription-required error, except choosing a plan and generating a reservation voucher (which renders saved data); reads, exports, sign-in, sign-out, reading the signed-in user's profile and the owner's plan screens keep working; no AI call is made for the account, and guest WhatsApp messages get a fixed unavailable reply and are stored; no proactive messages are sent to the account's guests.
- **FR-015a**: An account in `trial` MUST hold at most one hotel by default (configurable). Adding another (today only a super admin can add hotels) is refused with a distinct trial-hotel-limit error; a super admin MUST be able to raise the limit for one account, recorded with the super admin as actor. The limit stops applying once the subscription is active.
- **FR-016**: The account owner MUST be notified when the trial has 3 days left, 1 day left, and when it has ended; each notice once.

**Plan changes**

- **FR-017**: Only the account owner MUST be able to choose, change, cancel or resume a subscription through the hotel routes. Other admins MUST be able to view it only when they reach every hotel of the account, because orders list every hotel by name and room count; an admin who reaches fewer MUST be refused. Employees MUST NOT see it, whatever their staff role (billing is admin-only and is not a grantable staff permission).
- **FR-018**: Plan-changing requests MUST be refused during an impersonation session.
- **FR-018a**: While a subscription has custom terms, self-serve plan changes (upgrade, downgrade, scheduled change) MUST be refused with a distinct contact-the-platform error. Viewing, cancelling, resuming and buying top-ups MUST still work. Only a super admin can change or remove the custom terms.
- **FR-019**: A change to a plan with a higher total platform fee for the account MUST apply immediately, create an upgrade order equal to the fee difference per hotel multiplied by the remaining fraction of the current period, and add the full difference in included credits to the account's credit balance (granted through SPEC-111), valid for 12 months from the upgrade and not reset at period end. A downgrade never removes credits already in the balance.
- **FR-020**: A change to a plan with an equal or lower total platform fee MUST be scheduled for the next renewal. A newer scheduled change replaces an older one; the owner may cancel a scheduled change.
- **FR-021**: Cancelling MUST keep full service until the current period ends and prevent the next renewal; resuming before the end MUST undo it.

**Orders**

- **FR-022**: At each renewal, and when a plan is chosen from `trial` or `expired`, the system MUST create one order for the account listing, for each hotel that belongs to the account at that moment, its room count, its band and its fee, and the total. Creation MUST be idempotent per subscription and period.
- **FR-023**: A hotel added mid-period MUST create an order for its band's fee prorated for the rest of the period. A hotel removed mid-period MUST NOT be refunded. Room-count changes MUST take effect at the next period only.
- **FR-023a**: Catalogue prices (platform fees and top-up packs) MUST be net of VAT. Every order MUST add one VAT line at the VAT rate in effect when it is created (configurable, 14 % by default) and store that rate, so a later rate change never alters an existing amount. Totals MUST be rounded to the smallest currency unit, VAT computed on the net subtotal.
- **FR-024**: Orders MUST be stored with their currency and MUST NOT be changed after creation; corrections are new entries (credit notes are out of scope; a super admin can record an adjustment entry with a reason).
- **FR-025**: Orders MUST be exposed to SPEC-112 as what must be collected; this spec does not collect them.

**Credits interface**

- **FR-026**: For each period, and for the trial, the subscription MUST expose the included credit allowance and its validity (period start to end), so SPEC-111 can grant it. Upgrades MUST expose the additional allowance and its moment.
- **FR-027**: Credit rates in the subscription snapshot MUST be the ones SPEC-111 uses to price each AI action for that account.

**Seats and reporting**

- **FR-028**: The number of rooms per hotel MUST be recounted as a seat alongside the existing ones (properties, users, guests, stays), counting rooms that are not deleted, whatever their status.
- **FR-029**: Super-admin margin reports and the AI cost-overrun alert MUST read revenue from the account's platform orders overlapping the requested range, apportioned by time, net of VAT, converted to USD with a super-admin-maintained, effective-dated exchange rate per currency, and MUST show a null margin with a reason when there is no order or no rate. The hand-filled monthly contract value MUST be removed.
- **FR-029a**: Hotel-facing screens MUST never show provider cost or exchange rates; hotels see AI usage in credits only (built in SPEC-111).
- **FR-030**: Every subscription change (start, trial extension, plan change, scheduled change, cancellation, resume, expiry, renewal, custom terms, catalogue version migration) MUST be written to the event log with its actor (owner, super admin or system).
- **FR-031**: Super admins MUST be able to list accounts by subscription state and plan, and see each account's current plan, period, scheduled change, custom terms and orders.
- **FR-032**: Subscription information MUST be tenant-isolated: an account's owner and admins see only their own account's subscription and amounts.
- **FR-033**: Every plan version and top-up pack MUST carry its currency. The first catalogue is priced in EGP. An account's orders are in its subscription's currency; a self-serve change to a plan in another currency is refused; a super admin can assign such a plan, applied at the next renewal.

**Plan contents**

- **FR-034**: Plans MUST differ only by platform fee bands and included credits. Every plan includes every feature; there is no per-plan feature gating.

### Key Entities

- **Plan**: a product offered for sale; has versions and a status.
- **Plan version**: the priced terms at a point in time — billing period, currency, room-count bands with fees, included credits, the credit-rate version it uses. Immutable once published.
- **Room-count band**: a range of room counts and the platform fee per hotel in that range, within a plan version.
- **Exchange rate**: a super-admin-entered rate from a plan currency to USD, effective from a date, used only for margin.
- **Credit-rate version**: the number of credits each AI action and outbound WhatsApp message costs; versioned and immutable once in use.
- **Top-up pack**: a catalogue entry for extra credits with a price and 12-month validity.
- **Subscription**: one per account; its state, current period, snapshot of the sold terms, optional custom terms, pending plan choice (awaiting first payment), scheduled change, and cancellation flag.
- **Subscription period**: one billing period with start, end, included credit allowance and the terms used.
- **Order**: what an account owes for a period, an upgrade, or a hotel added mid-period, with one line per hotel; immutable; collected by SPEC-112.
- **Subscription event**: an entry in the existing event log recording a change and its actor.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: 100 % of accounts created through registration or by a super admin have a subscription the moment they exist.
- **SC-002**: An owner can choose a plan in under 1 minute from opening the plan screen.
- **SC-003**: Every expired trial is read-only within one scheduler cycle of its end time, and becomes fully usable again within seconds of its first payment being confirmed.
- **SC-004**: For any period, the order can be recomputed by hand from the stored lines (hotels, room counts, bands, fees, proration) and matches exactly, to the smallest currency unit.
- **SC-005**: Changing a published plan changes the next renewal amount for 0 existing subscribers unless a super admin migrates them.
- **SC-006**: Running renewal or expiry twice for the same moment creates 0 duplicate periods or amounts.
- **SC-007**: 0 employees and 0 users of another account can read an account's subscription or amounts.
- **SC-008**: Margin reports show revenue from subscriptions for 100 % of accounts with an order and an exchange rate, and no figure from a hand-filled value.

## Assumptions

- Billing is monthly only in MVP; annual billing and discounts are post-MVP.
- Prices, bands and credit rates are entered by a super admin as data; this spec ships no real prices, only test fixtures (in EGP).
- Proration is by time: the fraction of the current period remaining at the moment of the change, measured in seconds.
- VAT is the only tax, at one platform-wide rate for Egypt; other jurisdictions and tax-exempt customers are out of scope until a second country is sold. Formal tax-invoice requirements (for example e-invoicing registration) belong with SPEC-112.
- "Higher" or "lower" plan is decided by the account's total platform fee for the current period under each plan; equal counts as a downgrade (scheduled).
- Existing development accounts get a trial when the feature is migrated; there is no production data (no backfill or rollback design needed).
- Trial credits do not carry into the first paid period; the trial allowance ends when the trial does.
- Read-only blocks hotel writes made by staff; scheduled system work that only maintains data (for example recounts) keeps running, and AI work does not run.
- The one-time onboarding allowance for knowledge processing (D27) and all credit spending are SPEC-111.
- The account owner is the user holding the account's owner role; there is at most one.
- Data retention after expiry is unchanged by this spec (an open commercial decision, PGRIP §9 question 6).
