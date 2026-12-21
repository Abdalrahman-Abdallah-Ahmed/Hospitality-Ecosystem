# Feature Specification: Plans as Bundles

**Feature Branch**: `045-plan-bundles`

**Created**: 2026-12-19

**Status**: Built on branch `045-plan-bundles` (2026-12-21); `composer test` 4777 passed

**Input**: User description: "Restructure subscription plans as bundles instead of room-count price bands. Each plan offers: up to N hotels, up to M rooms per hotel, and X AI credits per month (example: plan X offers up to 3 hotels, 30 rooms per hotel and 5000 credits). Remove the per-hotel room-count price bands. The room limit is per hotel for every plan, including the Free plan and trials (Free stays 1 hotel of up to 30 rooms). Adding rooms past a hotel's limit is refused with an upgrade prompt, and choosing a plan smaller than the account already is (hotels or rooms per hotel) is refused. Builds on spec 044."

## Context

Today a plan is priced per hotel by room count: Starter charges one fee for a hotel of up to 30
rooms, another for 31–100 and another for 101+, and each hotel of the account is charged by its
own band. A plan is really three prices, an owner cannot tell what they will pay without counting
rooms, and a hotel that grows changes the bill inside the same plan.

This feature makes every plan a **bundle** an owner can read at a glance: up to **N hotels**, up to
**M rooms per hotel**, **X AI credits a month**, the AI features it includes (spec 044) and its
price. A hotel that needs more rooms, or an account that needs more hotels, moves to a bigger
plan. Room-count price bands disappear.

Spec 044 added plan limits, but its room limit counts rooms across the whole account. This feature
makes the room limit **per hotel** everywhere, the Free plan and trials included (Free stays
1 hotel of up to 30 rooms, so nothing changes for it in practice).

**Who uses it**: account owners (compare plans, choose one, see their usage), hotel staff (refused
when adding a room past the limit), super admins (define bundles), the frontend team (new plan
shape, new refusal details).

## Clarifications

### Session 2026-12-19 (discussion before the spec)

- Q: How is a plan priced once each plan has a single rooms-per-hotel limit? → A: A plan is a
  bundle: up to N hotels, up to M rooms per hotel and X credits (example: 3 hotels, 30 rooms per
  hotel, 5000 credits).
- Q: A hotel over its plan's room limit? → A: Adding rooms past it is refused; choosing a plan
  smaller than the account already is, is refused.
- Q: Per-hotel room limit for Free and trials too? → A: Yes, one rule everywhere.
- Q: Delivery? → A: A new spec (045) after committing 044.
- Q: Is a plan's price for the whole account or per hotel? → A: For the whole account: 1, 2 or 3
  hotels within the limit all pay the plan's price.

### Session 2026-12-21

- Q: A smaller plan is scheduled, then the account outgrows it before the month ends? → A: The
  account stays on its current plan: the scheduled change is dropped, the current plan renews at
  its price, and the owner is told why.
- Q: The owner chose Free for next month, but the account no longer fits Free at the month's end?
  → A: The account becomes read-only, as today (spec 044), with no new order; the owner is told why.
- Q: Which plans do development and demo databases start with? → A: Free plus three paid plans:
  Starter, Growth and Enterprise (terms under Assumptions).

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Compare and choose a bundle (Priority: P1)

An owner opens the plan picker and sees each plan as a bundle: price, number of hotels, rooms per
hotel, monthly credits and included AI features. They choose the plan that fits and pay one
price for it.

**Why this priority**: It is the change the owner sees; every other story follows from it.

**Independent Test**: Publish two bundles; the plan list shows each one's price, hotel limit,
rooms-per-hotel limit, credits and features, with no room-count bands; choosing one creates a
first order for exactly that price.

**Acceptance Scenarios**:

1. **Given** published plans, **When** an owner lists them, **Then** each shows its price, hotel limit, rooms-per-hotel limit, monthly credits and AI features, and no room-count bands.
2. **Given** an account on a trial with 2 hotels of 20 rooms, **When** the owner chooses a plan of up to 3 hotels and 30 rooms per hotel, **Then** the first order is for the plan's price, whatever the account's room count.
3. **Given** an account with a hotel of 45 rooms, **When** the owner chooses a plan of up to 30 rooms per hotel, **Then** it is refused with the limit that does not fit (rooms per hotel, the allowed number, and the hotel that is over).
4. **Given** an account with 4 hotels, **When** the owner chooses a plan of up to 3 hotels, **Then** it is refused with the hotel limit.

---

### User Story 2 - Rooms per hotel are limited (Priority: P1)

Staff add rooms to a hotel until it reaches its plan's rooms-per-hotel limit. Past it, adding a
room is refused with the limit and an upgrade prompt. Other hotels of the account are not affected
by one full hotel.

**Why this priority**: The bundle means nothing if the limit is not held, and it replaces 044's
account-wide room count.

**Independent Test**: On a plan of 30 rooms per hotel, a hotel with 30 rooms cannot add one; the
account's other hotel with 10 rooms can.

**Acceptance Scenarios**:

1. **Given** a hotel at its plan's rooms-per-hotel limit, **When** staff add a room (one by one, setup wizard, import or the AI advisor), **Then** it is refused with the hotel's limit and current count.
2. **Given** two hotels on a plan of 30 rooms per hotel, one with 30 rooms and one with 10, **When** staff add a room to the second, **Then** it succeeds.
3. **Given** an account on the Free plan or a trial, **When** its hotel reaches 30 rooms, **Then** adding one is refused the same way (Free stays 1 hotel of up to 30 rooms).
4. **Given** a super admin moves a hotel into an account, or restores a deleted one, **When** that hotel has more rooms than the plan allows per hotel, **Then** it is refused.

---

### User Story 3 - Upgrading, downgrading and growing (Priority: P2)

An owner whose hotel is full, or who needs another hotel, upgrades to a bigger bundle: the
difference is charged for the rest of the month and the new limits and credits apply at once. A
smaller bundle applies at the next month, and only if the account fits it. Adding a hotel within
the plan's hotel limit costs nothing extra.

**Why this priority**: Growth is how bundles earn more; it replaces the per-hotel band charges.

**Independent Test**: Upgrade from a 1-hotel to a 3-hotel bundle mid-month: an order for the
prorated price difference, the new credits, and a second hotel can be added at no charge.

**Acceptance Scenarios**:

1. **Given** an active account, **When** the owner chooses a plan with a higher price, **Then** it applies now, with an order for the price difference for the rest of the period and the difference in credits.
2. **Given** an active account, **When** the owner chooses a plan with a lower or equal price that the account fits, **Then** it is scheduled for the next period.
3. **Given** an active account within its plan's hotel limit, **When** a hotel is added, **Then** no order is made.
4. **Given** a smaller paid plan scheduled for the next period, **When** the period ends and a hotel has more rooms than it allows, **Then** the account renews on its current plan and the owner is told why.
5. **Given** a renewal, **When** the period order is made, **Then** it is the plan's price, whatever the number of hotels and rooms.

---

### User Story 4 - The super admin defines bundles (Priority: P2)

A super admin creates and versions plans as bundles: price, currency, hotel limit, rooms-per-hotel
limit (either may be unlimited), monthly credits and AI features. Custom terms for one account
use the same shape. The Free plan is a bundle priced at zero.

**Why this priority**: Without it there is nothing to sell; it can follow the owner-facing stories
in delivery but not in usefulness.

**Independent Test**: Create a plan "3 hotels, 30 rooms per hotel, 5000 credits, 4,000 EGP",
publish it, and see it offered; set custom terms of 5 hotels and 6,000 EGP for one account and see
its next order use them.

**Acceptance Scenarios**:

1. **Given** a super admin, **When** they create a plan with a price, a hotel limit, a rooms-per-hotel limit, credits and features, **Then** it is saved as a draft version without bands.
2. **Given** a plan, **When** either limit is left empty, **Then** that limit is unlimited.
3. **Given** custom terms for one account, **When** they set a price, limits and credits, **Then** the next order and the account's limits use them.
4. **Given** the Free plan, **When** its version's price is above 0, **Then** it is refused (as in 044).

### Edge Cases

- A hotel already over the limit (a super admin lowered it, or custom terms ended) keeps its rooms usable; only adding is refused.
- Two room additions at the same time cannot both pass the limit.
- An account removes a hotel mid-period: no refund, as today.
- A plan with an unlimited rooms-per-hotel limit never refuses rooms; with an unlimited hotel limit, never refuses hotels.
- The trial's limits are the Free plan's (1 hotel, 30 rooms per hotel); a super admin can still raise them for one account.
- Orders already made keep their amounts and lines.
- An owner chooses a plan and outgrows it before paying: the payment still starts the plan. Existing hotels and rooms stay usable; only adding is refused.

## Requirements *(mandatory)*

### Functional Requirements

**Plans**

- **FR-001**: Every plan version MUST state one monthly price for the account, its currency, a hotel limit, a rooms-per-hotel limit, monthly AI credits and its AI features. Either limit may be unlimited.
- **FR-002**: Plan versions MUST NOT have room-count price bands any more.
- **FR-003**: A subscription MUST keep the price, limits, credits and features of the version it bought, unchanged by later edits, as today.
- **FR-004**: Custom terms for one account MUST be able to set its price, limits and credits.

**Limits**

- **FR-005**: The room limit MUST apply per hotel for every plan, the Free plan and trials included.
- **FR-006**: Adding a room to a hotel that would pass its rooms-per-hotel limit MUST be refused with the limit, the hotel's current count and the hotel, whichever way the room is added (one by one, setup wizard, import, AI advisor), and two additions at once MUST NOT both pass.
- **FR-007**: Adding or moving in a hotel MUST be refused when the account is at its hotel limit or the hotel has more rooms than the rooms-per-hotel limit.
- **FR-008**: Choosing or assigning a plan MUST be refused when the account has more hotels than its hotel limit, or any hotel with more rooms than its rooms-per-hotel limit; the refusal names the limit and, for rooms, the hotel. A super admin's bulk migration skips the accounts that do not fit, as today (spec 044).
- **FR-009**: A hotel already over its limit MUST keep its existing rooms usable.

**Charges**

- **FR-010**: A period order MUST be the plan's price for the period, one amount for the account, whatever the number of hotels and rooms; the price is for the whole account, not per hotel.
- **FR-011**: Adding a hotel within the hotel limit MUST NOT create an order.
- **FR-012**: An upgrade (a plan with a higher price) MUST apply at once with an order for the price difference, prorated for the rest of the period, and the difference in credits; a cheaper or equal plan MUST apply at the next period.
- **FR-012a**: When a scheduled smaller paid plan no longer fits the account at the period end, the change MUST be dropped, the current plan MUST renew at its price, and the owner MUST be told which limit did not fit.
- **FR-012b**: When the owner chose Free and the account no longer fits it at the period end, the account MUST become read-only with no new order, and the owner MUST be told which limit did not fit.
- **FR-013**: Orders already made MUST keep their amounts and lines.

**Visibility**

- **FR-014**: The plan list and the subscription MUST show each plan's price, limits, credits and features, and the subscription MUST show the account's usage: hotels used of the limit, and per hotel, rooms used of the rooms-per-hotel limit.
- **FR-015**: Every refusal for a limit MUST carry which limit, its maximum, the current count and, for rooms, the hotel, so clients can show an upgrade prompt. A notice MUST name a hotel only to a recipient who can reach that hotel.

### Key Entities

- **Plan version**: price, currency, hotel limit, rooms-per-hotel limit, monthly credits, AI features; no bands.
- **Subscription terms**: the copy of the above the account bought (or its custom terms).
- **Order**: one line for the plan's period (or the upgrade difference) instead of one line per hotel and band.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: An owner can state what a plan costs and what it includes from the plan list alone, with no room-count calculation.
- **SC-002**: 100% of period orders equal the plan's price for the period (or its custom price).
- **SC-003**: No hotel can pass its rooms-per-hotel limit through any way of adding rooms.
- **SC-004**: An owner can upgrade to a bigger bundle in under 3 minutes, payment included.
- **SC-005**: A super admin can define a new bundle without a code change.

## Assumptions

- No real customers exist yet (development stage). Existing test plans, subscriptions and orders are converted in place: a plan takes the price of its first band, and orders keep their amounts. New databases are seeded with the bundles below.
- Seeded sample bundles, changeable by a super admin. The paid plans include every AI feature, and their sample prices reuse today's Starter and Pro amounts:

  | Plan | Hotels | Rooms per hotel | Credits a month | Sample price (EGP a month) |
  | --- | --- | --- | --- | --- |
  | Free (concierge only) | 1 | 30 | 100 | 0 |
  | Starter | 1 | 50 | 1,000 | 1,500 |
  | Growth | 3 | 100 | 5,000 | 4,500 |
  | Enterprise | unlimited | unlimited | 15,000 | 7,500 |

- Billing stays monthly; VAT, payment, top-ups and credits rules are unchanged (specs 034–036, 038, 044).
- The Free plan, its fallback mark and its behaviour (spec 044) are unchanged apart from the per-hotel room limit.
- Out of scope: annual billing, add-on packs for extra hotels or rooms, per-room pricing.
