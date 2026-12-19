# Feature Specification: Free Plan After the Trial

**Feature Branch**: `044-free-plan`

**Created**: 2026-12-19

**Status**: Built on branch `044-free-plan` (2026-12-19), not yet committed

**Input**: User description: "a plan that has all access to the platform services except the AI features, it's free, used by default for new accounts with 200 credits", refined in discussion on 2026-12-18/19 into a reverse trial: every account starts on the full trial, then drops to a free plan with a small monthly AI allowance instead of becoming read-only.

## Context

Today every new account gets a 14-day trial with everything and 200 AI credits (spec 034, 035).
When the trial ends without a payment, the account becomes read-only: staff can still look at
their data but cannot record a reservation, a check-in or a task, and every AI feature stops. For
a small hotel running its day on the platform, day 15 is a hard stop.

The launch goal is fast adoption among small hotels (under about 30 rooms), signing up on their
own as well as through sales, many of them with no system today. A hard stop pushes some to pay
but loses the rest, along with their data.

This feature adds a **Free plan**. When a trial ends without a payment, the account moves to Free
instead of becoming read-only. Free keeps the whole operational platform (rooms, reservations,
stays, guests, housekeeping, maintenance, tasks, activities) and a small monthly AI allowance for
the guest concierge only. The paid plans keep everything. Running out of credits, hitting a limit
or reaching for a feature outside Free is the reason to upgrade.

**Who uses it**: account owners (they see their plan, upgrade or downgrade), hotel staff (they keep
working after the trial), super admins (they set Free's terms like any other plan), and the
frontend team (new plan state, refusal reasons and upgrade prompts).

## Clarifications

### Session 2026-12-18 (discussion before the spec)

- Q: Free with no AI at all, or a small AI allowance? → A: A small allowance, concierge only.
  Free without AI hides the product's main value, so hotels would see no reason to upgrade.
- Q: Replace the trial, or keep it? → A: Keep the 14-day full trial (reverse trial); Free starts when it ends.
- Q: Goal and market? → A: Fast adoption; small hotels; self-serve signup and direct sales; mixed
  (some hotels have a system, many do not).

### Session 2026-12-19

- Q: An account over Free's limits when its trial ends? → A: Limit rooms and hotels during the
  trial. The trial carries Free's hotel and room limits, so no account can be over them when the
  trial ends. A paid account over the limits cannot downgrade to Free, and a cancelled one becomes
  read-only at its period end (derived from this answer).
- Q: How many AI credits does Free give each month? → A: 100 (with 1 hotel, up to 30 rooms,
  concierge only). Set by a super admin, not fixed in the product.
- Q: What happens when a cancelled paid plan's paid month ends? → A: The account drops to Free
  (when within Free's limits) instead of becoming read-only.
- Q: Can Free accounts buy top-up credits without subscribing? → A: Yes.
- Q: Are idle Free accounts closed or cleaned up? → A: No, kept indefinitely for now; revisit with real numbers.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - The trial ends and the hotel keeps working (Priority: P1)

A small hotel signs up, uses everything for 14 days and does not pay. On day 15 the account moves
to the Free plan. Staff keep recording reservations, check-ins, housekeeping and tasks as before.
Guests still get concierge replies on WhatsApp while the monthly allowance lasts. The owner is told
the account is now on Free and what it no longer has.

**Why this priority**: This is the whole point of the feature: no hard stop on day 15.

**Independent Test**: Let a trial end with a Free plan published; then create a reservation, check a
guest in and send a guest WhatsApp message. All succeed, and the account shows the Free plan.

**Acceptance Scenarios**:

1. **Given** an account whose trial ends today without a paid plan, **When** the trial end is processed, **Then** the account is on the Free plan, can still write, and its owner receives a "moved to Free" notice.
2. **Given** an account on Free, **When** a staff member creates a reservation, checks a guest in or creates a task, **Then** it succeeds as on a paid plan.
3. **Given** an account that moved to Free, **When** its first Free month starts, **Then** it receives Free's monthly AI credits, and any trial credits left are gone.
4. **Given** an account on Free, **When** a month passes, **Then** a new month starts with a fresh allowance and no order or amount due is created.
5. **Given** a trial in its last 3 days, **When** the trial-ending reminders go out, **Then** they say the account will move to Free and name what it will lose.

---

### User Story 2 - AI outside Free is refused clearly (Priority: P1)

On Free, only the guest concierge uses AI. The AI advisor, AI insights, recommendations (including
the concierge offering activities to guests) and proactive WhatsApp messages are not available.
Staff who reach for them get a clear answer that the feature is not in their plan, which the
dashboard shows as an upgrade prompt. Guests never notice: the concierge answers without offers,
and proactive messages are simply not sent.

**Why this priority**: It defines what Free is. Without it Free would be a paid plan for nothing.

**Independent Test**: On a Free account, open the advisor and request insights: both are refused
with the "not in your plan" reason, and no credits are spent. Send a guest message: the concierge
answers and spends credits.

**Acceptance Scenarios**:

1. **Given** an account on Free, **When** an admin asks the AI advisor a question, **Then** it is refused with a "not in your plan" reason and no credits are spent.
2. **Given** an account on Free, **When** insights or recommendations would be generated (on request or on schedule), **Then** none are generated and no credits are spent.
3. **Given** an account on Free, **When** a proactive message trigger fires for a guest, **Then** no message is sent.
4. **Given** an account on Free with credits left, **When** a guest messages the hotel, **Then** the concierge answers, without offering activities or upsells.
5. **Given** an account on Free with no credits left, **When** a guest messages the hotel, **Then** the guest gets the existing "credits exhausted" reply and staff are told as today.
6. **Given** an account that upgrades from Free to a paid plan, **When** the paid plan starts, **Then** every AI feature works again.

---

### User Story 3 - Upgrading from Free and going back (Priority: P2)

An owner on Free picks Starter or Pro and pays. The paid plan starts at the moment of payment, with
its credits and every feature. An owner on a paid plan can choose Free; the change happens at the
end of the month already paid. A cancelled paid plan also drops to Free at the end of its period.

**Why this priority**: Upgrading is how Free earns money. Downgrading keeps a leaving customer on the platform.

**Independent Test**: Upgrade a Free account by paying a first order; check the paid plan and its
credits. Downgrade a paid account; check it stays paid until the period ends, then is on Free.

**Acceptance Scenarios**:

1. **Given** an account on Free, **When** the owner chooses a paid plan, **Then** a first order is created and nothing changes until it is paid.
2. **Given** that order is paid, **When** payment is confirmed, **Then** the paid plan starts at that moment, Free's remaining monthly credits are gone, and the paid plan's credits are granted.
3. **Given** an account on a paid plan, **When** the owner chooses Free, **Then** the account stays on the paid plan until the end of the paid period and then moves to Free, with no refund.
4. **Given** a cancelled paid subscription, **When** its paid period ends, **Then** the account moves to Free instead of becoming read-only.
5. **Given** an account in grace or suspended for an unpaid order, **When** the owner chooses Free, **Then** it is refused until the overdue orders are paid; an account suspended for non-payment stays read-only.

---

### User Story 4 - Free's limits (Priority: P2)

Free allows 1 hotel and up to 30 rooms, and the trial has the same limits, so a trial never ends
over them. An account on trial or Free cannot add a second hotel or a room past the limit; it is
told the limit and offered an upgrade. A paid account over the limits cannot downgrade to Free.

**Why this priority**: Without limits a large hotel could run on Free forever; the limits make Free fit small hotels only.

**Independent Test**: On a Free account with 30 rooms, add a room (refused with the limit), then
upgrade and add it (accepted).

**Acceptance Scenarios**:

1. **Given** an account on Free with 30 rooms, **When** staff add a room, generate rooms in setup or import rooms, **Then** rooms past the limit are refused with a "plan limit" reason and the limit.
2. **Given** an account on Free with 1 hotel, **When** the owner adds a hotel, **Then** it is refused with a "plan limit" reason.
3. **Given** an account on trial with 30 rooms, **When** staff add a room, **Then** it is refused with a "plan limit" reason, and the owner can lift it by choosing and paying a paid plan.
4. **Given** an account on Free, **When** rooms are deleted to fall under the limit, **Then** adding rooms up to the limit works again.
5. **Given** a paid account with 45 rooms, **When** the owner chooses Free, **Then** it is refused with a "plan limit" reason until the account fits Free's limits.
6. **Given** a cancelled paid account with 45 rooms, **When** its paid period ends, **Then** it becomes read-only, as today, instead of moving to Free.

---

### User Story 5 - The super admin sets Free's terms (Priority: P3)

A super admin defines Free like any other plan: name, monthly credits, which AI features it includes,
hotel limit and room limit, with every price at 0. One published plan is marked as the free fallback.
Changing Free's terms makes a new version, as for paid plans; accounts move to it at their next month.
The super admin can see how many accounts are on Free.

**Why this priority**: Terms will change after launch as costs and conversion become known, without a code change.

**Independent Test**: Create and publish a Free plan with 50 credits; let a trial end; the account
gets 50 credits. Publish a version with 80; at the next month the account gets 80.

**Acceptance Scenarios**:

1. **Given** a super admin, **When** they create a plan with a price of 0, AI features, a hotel limit and a room limit, and mark it as the free fallback, **Then** it is saved and only one plan holds the mark.
2. **Given** no published free fallback plan, **When** a trial ends, **Then** the account becomes read-only as today.
3. **Given** paid plans, **When** a super admin sets their AI features and limits, **Then** the same rules apply to them (paid plans default to every feature and no limits).
4. **Given** the super admin account list or dashboard, **When** viewed, **Then** accounts on Free are shown and counted separately from trial and paying accounts.

### Edge Cases

- An owner buys a top-up on Free: allowed; top-up credits pay only for features in the plan (the concierge on Free).
- The account's own credit budget per hotel (spec 035) still applies on Free.
- A trial extended by a super admin moves to Free only when the extended trial ends.
- An owner chooses a paid plan during the trial but has not paid when the trial ends: the account moves to Free, and the unpaid choice stays payable; paying it starts the paid plan.
- A Free account is never in grace or suspended for payment, since it never has an amount due.
- Free's version changes while an account is mid-month: the account keeps its current terms until its next month.
- A super admin unmarks or retires the free fallback plan: accounts already on it keep it; new trial ends become read-only until another plan is marked.
- An impersonating super admin cannot change the plan (existing impersonation rules).
- Knowledge-base indexing and guest memory, which the concierge uses, keep working on Free and spend credits at the existing rates.

## Requirements *(mandatory)*

### Functional Requirements

**Plan terms**

- **FR-001**: Every plan version MUST state which AI features it includes (guest concierge, AI advisor, AI insights, recommendations, proactive messages), a hotel limit and a room limit (either limit may be "none").
- **FR-002**: A plan whose every price is 0 MUST be markable as the free fallback; at most one published plan holds the mark.
- **FR-003**: A subscription MUST keep the AI features and limits of the plan version it is on, unchanged by later edits, until it moves to a newer version at the start of a month (as prices do today).
- **FR-004**: Existing and seeded paid plans MUST include every AI feature and have no limits, so nothing changes for paying accounts.

**Trial end and moving to Free**

- **FR-005**: When a trial ends without a paid plan having started, the account MUST move to the free fallback plan and stay able to write. If no free fallback plan is published, it MUST become read-only as today.
- **FR-006**: When a cancelled paid subscription reaches the end of its paid period, the account MUST move to Free (or become read-only if none is published, or if the account is over Free's limits, FR-015a).
- **FR-007**: An account suspended for an unpaid order MUST stay read-only; Free MUST NOT be a way to leave a debt behind. An owner MUST NOT be able to choose Free while orders are overdue.
- **FR-008**: An account on Free MUST start a new month every month, receive Free's monthly credits at each start, and MUST NOT get any order or amount due.
- **FR-009**: Trial credits left when the trial ends MUST expire, as they do today.

**AI on Free**

- **FR-010**: An AI feature not included in the account's plan MUST be refused before any model call, MUST spend no credits, and MUST be reported with a "not in your plan" reason that clients can show as an upgrade prompt.
- **FR-011**: The concierge on a plan without recommendations MUST answer guests without offering activities or upsells.
- **FR-012**: Proactive messages MUST NOT be sent for an account whose plan does not include them.
- **FR-013**: Scheduled AI work (insights, recommendations) MUST skip accounts whose plan does not include it.

**Limits**

- **FR-014**: Adding a hotel or a room that would take the account past its plan's limit MUST be refused with a "plan limit" reason, the limit and the current count, whichever way the room is added (one by one, setup wizard, import).
- **FR-015**: A trial MUST carry the hotel and room limits of the free fallback plan (or today's trial hotel limit and no room limit when none is published), enforced as in FR-014.
- **FR-015a**: An owner MUST NOT be able to choose Free while the account is over Free's limits; a cancelled paid account over them MUST become read-only at its period end instead of moving to Free.
- **FR-015b**: An account over its limits (for example after a super admin lowers them) MUST keep all its existing hotels and rooms usable.

**Changing plan**

- **FR-016**: Choosing a paid plan from Free MUST work like a first payment: an order is created, nothing changes until it is paid, and the paid plan starts at the moment of payment with its credits; Free's remaining credits expire then.
- **FR-017**: Choosing Free from a paid plan MUST take effect at the end of the current paid period, without refund.
- **FR-018**: Accounts on Free MUST be able to buy top-up credits.

**Notices, reporting, audit**

- **FR-019**: The owner MUST get a notice when the account moves to Free, saying what it keeps and what it loses, in English and Arabic.
- **FR-020**: Trial-ending reminders MUST say the account will move to Free (when a free fallback plan is published).
- **FR-021**: Every move to or from Free MUST be recorded in the platform event log with its cause (trial ended, cancellation ended, owner downgrade, upgrade paid).
- **FR-022**: The super admin views MUST show accounts on Free separately from trial and paying accounts.

### Key Entities

- **Plan version**: gains included AI features, hotel limit and room limit.
- **Plan**: gains the free fallback mark (at most one published).
- **Subscription**: can now be on the free fallback plan while active; its saved terms carry the features and limits.
- **Credit grant**: Free's monthly allowance, granted like any plan's monthly credits.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: 100% of accounts whose trial ends without payment, while a free fallback plan is published, can still record reservations and check-ins the next day.
- **SC-002**: No account on Free ever has an order, an amount due, grace or a payment suspension.
- **SC-003**: AI features outside the plan spend 0 credits; every such attempt is refused with the "not in your plan" reason.
- **SC-004**: An owner on Free can move to a paid plan in under 3 minutes, payment included.
- **SC-005**: A super admin can change Free's credits, features or limits without a code change, and accounts receive the new terms at their next month.
- **SC-006**: Within 3 months of launch the super admin can report how many accounts are on Free and how many upgraded from Free.

## Assumptions

- Free's starting terms are 100 credits a month, 1 hotel, up to 30 rooms and the guest concierge only; a super admin can change them.
- The concierge's supporting work (knowledge indexing, guest memory) counts as part of the concierge feature on Free.
- The 14-day trial and its 200 credits are unchanged; its hotel limit and new room limit come from the free fallback plan. A super admin can still raise one account's trial limits.
- No production data exists yet (development stage), so no existing accounts need moving.
- Paying, top-up packs, credit rates and the payment gateway are unchanged (specs 034–036, 038).
- Free months follow the same monthly calendar as paid plans.
- Out of scope: closing or cleaning up idle Free accounts (kept indefinitely), annual plans, trials of a different length per plan, feature limits other than AI, hotels, and rooms.
