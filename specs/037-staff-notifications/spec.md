# Feature Specification: Staff Notifications — Permission-Based Recipients, In-App Delivery and New Notices

**Feature Branch**: `037-staff-notifications`

**Created**: 2026-12-06

**Status**: Draft

**Input**: User description: "add the suggested notifications and the suggested changes to the already made ones with respecting permissions"

## Context

Hotel users already have an in-app notification inbox (spec 035). Only three notices land
in it, all of them billing notices for the account owner. Every operational notice goes by
email only, and most of them go to "the hotel's admins" whatever staff roles grant. This
feature:

1. Changes who receives each existing notice: anyone holding the permission needed to act
   on it, not only admins.
2. Moves existing notices to the right channel (in-app, email, or both).
3. Adds the missing notices for events that need a person or are worth knowing about.
4. Lets each user choose whether optional notices also reach them by email.

### Notice catalogue

The **recipients** column names the permission a user must hold in the hotel the event
belongs to. Admins hold every permission, so they are always included. "Owner" means the
account owner. **Mandatory** notices cannot be switched off by email preference.

| # | Notice | Trigger | Recipients | Channel | Mandatory |
|---|---|---|---|---|---|
| **Existing, changed** | | | | | |
| E1 | Task assigned | A task is assigned to a user or their team | The assignees (unchanged) | Both | No |
| E2 | AI created a task | An AI agent creates a task on its own | `tasks.update` | Both | No |
| E3 | Guest asked to cancel a booking | The Concierge records a cancellation request | `bookings.update_status` | Both | No |
| E4 | Reservation created through WhatsApp | A reservation is created by the Concierge | `reservations.view` | In-app (email optional, off by default) | No |
| E5 | Automatic task has nobody to go to | A housekeeping or maintenance task has no team or no members | `teams.update` | Both | No |
| E6 | Trial ending or ended | Existing trial reminders | Owner | Both (was email) | Yes |
| E7 | Billing standing, payment, credit threshold | Existing billing events | Owner and the account's admins (payment: owner only), unchanged | Both (unchanged) | Yes |
| **New: someone has to act** | | | | | |
| N1 | Guest needs a person | The Concierge escalates a guest to staff | `conversations.view` | Both | No |
| N2 | Guest memory request | A guest asks to see or forget what the hotel remembers about them | `guest_memories.delete` | Both | No |
| N3 | Task overdue | An open task passes its due date | The assignees; after a further 2 hours still open, `tasks.update` too | Both | No |
| N4 | Reservation import failed | An import stops with a failure | The user who uploaded it | Both | No |
| N5 | WhatsApp connection down | Messages to guests fail because the platform's shared WhatsApp connection rejects the platform's credentials | Platform owner (as a platform alert, not a hotel notice) | Email | — |
| N6 | Voucher email failed | A reservation voucher email could not be delivered | The user who requested it, and `reservations.voucher_email` | Both | No |
| N7 | Admin added or owner changed | A user becomes an admin, an admin is removed, or ownership changes | Owner (and the user concerned) | Both | Yes |
| N8 | Knowledge document blocked by billing | Indexing stopped because credits ran out or the subscription is read-only | The uploader, and `knowledge_documents.update` | Both | No |
| **New: good to know** | | | | | |
| N9 | Reservation import completed | An import finishes, with row counts per outcome | The user who uploaded it | In-app | No |
| N10 | Knowledge document failed | Indexing failed for a reason other than billing | The uploader, and `knowledge_documents.update` | In-app | No |
| N11 | New AI insights ready | A new set of insights is generated for the hotel | `ai_insights.view` | In-app | No |
| N12 | Arrivals without a room | Daily morning summary: today's arrivals that have no room assigned | `reservations.assign_room` | In-app | No |
| N13 | Proactive messages skipped | Daily summary of guest messages not sent because of guardrails or no credits (only when there are some) | `recommendations.view` | In-app | No |
| N14 | Task completed | A task the user created is completed by someone else | The task's creator | In-app | No |
| N15 | Your access changed | The user's staff role or its permissions change | The user concerned | In-app | No |
| **New: email only** | | | | | |
| N16 | Monthly account statement | Start of each billing period: credits used, top-ups, payments | Owner | Email | No |
| N17 | Support session started | A platform super admin starts acting as the user | The user concerned | Email | Yes |

Unchanged and out of scope: the welcome email, user invitations, guest-facing emails
(guest notices, vouchers) and platform alerts to the platform owner. These stay email only
because they go to people outside the hotel's app, or must not depend on it.

## Clarifications

### Session 2026-12-06

- Q: How long should a notification stay in a user's inbox? → A: Delete 90 days after creation, read or not.
- Q: Who gets the email copy of a permission-based notice by default? → A: Every eligible user (employees and admins alike); each user can switch it off. No hotel-level defaults.
- Q: What language should notices use? → A: English only in this feature; Arabic arrives with a platform-wide localization spec.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Notices reach whoever can act on them (Priority: P1)

A front-desk employee whose staff role lets them change booking statuses gets the "guest
asked to cancel a booking" notice in their inbox and by email, as admins do. A housekeeper
without that permission never sees it.

**Why this priority**: Notices sent only to admins sit unread at hotels where staff do the
work. Sending a notice to someone who cannot act on it, or should not see the data in it,
breaks least privilege. Every other story relies on this rule.

**Independent Test**: Give one employee a role with `bookings.update_status` and another a
role without it. Raise a cancellation request. Only the first employee and the admins
receive it, both in-app and by email.

**Acceptance Scenarios**:

1. **Given** an employee whose role grants `bookings.update_status` in hotel A, **When** a guest of hotel A asks to cancel a booking, **Then** the employee gets the notice in-app and by email.
2. **Given** an employee without that permission, **When** the same happens, **Then** they get nothing.
3. **Given** an employee who holds the permission in hotel B only, **When** the request is in hotel A, **Then** they get nothing.
4. **Given** an employee who lost the permission after the event but before delivery, **When** delivery happens, **Then** they get nothing.
5. **Given** an admin whose account reaches hotel A, **When** the request is in hotel A, **Then** the admin receives it whichever hotel they last worked in.

---

### User Story 2 - Guest needs a person (Priority: P1)

When the Concierge escalates a guest, every user who may read guest conversations in that
hotel is told at once, in-app and by email, with the guest's name and the reason, so a
person answers before the guest gives up.

**Why this priority**: This is the most time-critical event in the system. Today the guest
waits until someone happens to open the task list.

**Independent Test**: Escalate a guest through the Concierge. Users with
`conversations.view` in that hotel get one notice per channel, and no one else does.

**Acceptance Scenarios**:

1. **Given** a guest the Concierge escalates, **When** the escalation is recorded, **Then** holders of `conversations.view` in the hotel get the notice in-app and by email, linking to the conversation.
2. **Given** a guest with an open escalation who asks again, **When** the request is merged into the open one, **Then** no second notice is sent.
3. **Given** a guest asking to see or forget their memories, **When** the request is recorded, **Then** holders of `guest_memories.delete` get the memory-request notice (N2), not the general escalation notice.

---

### User Story 3 - Existing staff notices also land in the inbox (Priority: P1)

Task assignments, AI-created tasks, cancellation requests, routing problems and trial
reminders appear in the in-app inbox as well as by email. WhatsApp reservations appear in
the inbox only, unless the user asks for email.

**Why this priority**: Staff work inside the app. Email-only notices are missed, and the
inbox exists but carries only billing.

**Independent Test**: Trigger each existing notice and check the recipient's inbox and
mailbox against the catalogue.

**Acceptance Scenarios**:

1. **Given** a task assigned to an employee, **When** it is assigned, **Then** the employee sees it in the inbox, unread, and receives the email.
2. **Given** a reservation created through WhatsApp, **When** it is created, **Then** holders of `reservations.view` see it in the inbox and get no email by default.
3. **Given** an owner whose trial ends in 3 days, **When** the reminder runs, **Then** it appears in the owner's inbox and by email.

---

### User Story 4 - Operational failures are surfaced (Priority: P2)

Users are told when work they started failed (an import, a voucher email, a knowledge
document blocked by billing) and when tasks go overdue. The platform owner is told when the
shared WhatsApp connection stops working.

**Why this priority**: Each of these fails silently today. The guest or the hotel only
finds out later, from the consequences.

**Independent Test**: Make each failure happen once and check that the catalogue's
recipients are told once.

**Acceptance Scenarios**:

1. **Given** an import that fails, **When** it stops, **Then** the uploader gets N4 with the failure reason, in-app and by email.
2. **Given** an open task whose due date has passed, **When** the overdue check runs, **Then** its assignees get N3 once. **When** it is still open 2 hours later, **Then** holders of `tasks.update` get it once.
3. **Given** a task completed before its due date, **When** the due date passes, **Then** no overdue notice is sent.
4. **Given** guest messages failing because the shared WhatsApp connection rejects the platform's credentials, **When** the first failure is seen, **Then** the platform owner gets one N5 alert, and at most one more per hour while it lasts. No hotel user is notified.
5. **Given** a voucher email that cannot be delivered, **When** delivery fails for good, **Then** the requester and holders of `reservations.voucher_email` get N6.

---

### User Story 5 - Each user chooses which optional notices email them (Priority: P2)

A user opens their notification settings, sees every notice they can receive, and switches
email off (or on) per notice. Mandatory notices are shown, but their email cannot be
switched off. The in-app inbox always receives every notice.

**Why this priority**: Adding email to many notices floods busy staff without a way to opt
out, and they then ignore all email from the system.

**Independent Test**: Switch off email for "task completed" and on for "WhatsApp
reservation". Trigger both and check the mailbox and inbox.

**Acceptance Scenarios**:

1. **Given** a user who switched off email for N3, **When** a task of theirs goes overdue, **Then** it appears in the inbox and no email is sent.
2. **Given** a user trying to switch off email for a mandatory notice, **When** they save, **Then** the change is refused with a message saying the notice is mandatory.
3. **Given** a user with no saved preferences, **When** they open their settings, **Then** each notice shows its catalogue default.
4. **Given** a user viewing their settings, **When** the list loads, **Then** it shows only notices they can receive with their current permissions and role.

---

### User Story 6 - Good-to-know notices and summaries (Priority: P3)

Users get in-app notices for completed imports, failed knowledge documents, new insights
and completed tasks they created. Users who assign rooms or follow recommendations get a
daily summary instead of one notice per item.

**Why this priority**: Useful but not urgent. Summaries keep volume low.

**Independent Test**: Run the morning summary for a hotel with two arrivals without rooms.
Holders of `reservations.assign_room` get one notice listing both. On a day with none, no
notice is sent.

**Acceptance Scenarios**:

1. **Given** two of today's arrivals have no room, **When** the morning summary runs, **Then** each holder of `reservations.assign_room` gets one in-app notice naming both reservations.
2. **Given** no arrivals without a room, **When** the summary runs, **Then** nothing is sent.
3. **Given** a task completed by the person who created it, **When** it completes, **Then** no N14 is sent.
4. **Given** an employee whose staff role is changed, **When** the change is saved, **Then** that employee gets N15, and the admin who made the change does not.

---

### User Story 7 - Account security and transparency notices (Priority: P3)

The owner is told whenever admin access in their account changes. A user is told by email
whenever a platform super admin starts a support session as them. The owner also gets a
monthly account statement.

**Why this priority**: These build trust and surface misuse. They are rare events.

**Independent Test**: Promote an employee to admin, then start an impersonation of that
user. The owner gets N7 and the user gets N7 and N17.

**Acceptance Scenarios**:

1. **Given** an owner, **When** another user is promoted to admin, removed as admin, or ownership moves, **Then** the owner and the user concerned get N7 in-app and by email.
2. **Given** a super admin starting a session as a user, **When** it starts, **Then** that user gets N17 by email, naming the time and stating that the session is time-limited and audited. N17 does not appear in the inbox.
3. **Given** a billing period starts, **When** the statement runs, **Then** the owner gets N16 by email with the previous period's credits used, top-ups and payments.

---

### Edge Cases

- **No eligible recipient**: if nobody holds the required permission in the hotel, the
  notice goes to the hotel's admins. If there are no admins, it goes to the owner. The
  event is still processed, and the gap is recorded so it can be looked into.
- **Recipient removed or suspended**: deleted, suspended or deactivated users get nothing,
  including in-app.
- **Underlying record gone**: if the task, reservation, import or document is deleted
  before delivery, nothing is sent.
- **Duplicate events**: one event yields at most one notice per recipient per channel, even
  if the event is processed twice. Daily summaries are sent at most once per hotel per day.
- **Actor is a recipient**: the user whose own action caused the event is not notified of
  it (for example, an employee assigning a task to themselves, or cancelling their own
  import).
- **Impersonation**: actions taken during a support session notify as if the impersonated
  user acted, except N17, which goes to that user. A support session can list the user's
  inbox but cannot mark notices read (unchanged from spec 035), and cannot change the user's
  email preferences.
- **Read-only account** (unpaid, expired): notices are still delivered, and users can still
  mark them read and change their email preferences.
- **Multi-hotel users**: a notice belongs to one hotel and names it. A user who reaches
  several hotels sees notices from each hotel in one inbox and can filter by hotel.
- **Guest data**: notice text names the guest and the reason, never conversation text or
  memory contents (constitution: guest conversations and memories are protected data).

## Requirements *(mandatory)*

### Functional Requirements

**Recipients and permissions**

- **FR-001**: Every hotel-scoped notice in the catalogue MUST go to exactly the users who, at
  delivery time, can reach the event's hotel and hold the catalogue's permission there.
  Admins count as holding every permission. An employee's permission comes from their staff
  role in that hotel, or from the employee defaults when they have no role.
- **FR-002**: Notices addressed to a specific person (assignee, uploader, requester,
  creator, the user concerned) MUST still check that the person can reach the hotel. No
  further permission is needed beyond what the catalogue names.
- **FR-003**: Permission and hotel access MUST be checked again at delivery time, not only
  when the event happens.
- **FR-004**: When no user qualifies under FR-001, the notice MUST fall back to the hotel's
  admins, then to the owner, and the fallback MUST be recorded.
- **FR-005**: Platform super admins MUST NOT receive hotel notices through their own
  account.
- **FR-006**: The user whose own action caused an event MUST NOT be notified of it, except
  for the security notices N7 and N17, which always reach the owner and the user concerned.

**Channels and inbox**

- **FR-007**: Each notice MUST be delivered on the channels the catalogue gives it, subject
  to the user's email preferences (FR-013 – FR-016).
- **FR-008**: Every in-app notice MUST carry a title, a short body, its hotel when it concerns
  one (account-level notices such as billing have none), and a link to the record it
  concerns when one exists. The in-app inbox list MUST be filterable by hotel
  and by notice kind.
- **FR-009**: Existing notices E1–E6 MUST start appearing in the in-app inbox as the
  catalogue states. Their email content stays as it is today.
- **FR-010**: Notice text MUST NOT include guest conversation text, guest memory contents,
  payment card data or credentials.
- **FR-011**: One event MUST produce at most one notice per recipient per channel, even if
  it is processed more than once.
- **FR-012**: Delivering a notice MUST NOT delay or fail the operation that caused it. A
  delivery failure is retried and logged.
- **FR-012a**: In-app notifications MUST be deleted 90 days after they were created, read
  or not, for every kind, mandatory ones included. Emails already sent are unaffected.

**Email preferences**

- **FR-013**: Each user MUST be able to list the notice kinds they can currently receive,
  with each kind's email setting, its default and whether it is mandatory.
- **FR-014**: Each user MUST be able to switch email on or off for each non-mandatory kind.
  Preferences belong to the user and apply in every hotel they reach. Defaults are the
  same for every eligible user, employee or admin, and there are no hotel-level defaults.
- **FR-015**: Mandatory kinds (E6, E7, N7, N17) MUST always be emailed. An attempt to
  switch one off MUST be refused.
- **FR-016**: The in-app inbox MUST receive every in-app-capable notice regardless of
  email preferences.

**New notices**

- **FR-017**: The system MUST send N1 when the Concierge escalates a guest to staff, and N2
  when the escalation is a memory request, to the catalogue's recipients. An escalation
  merged into one that is already open MUST NOT send again.
- **FR-018**: The system MUST check for overdue open tasks at least every 15 minutes. It
  MUST send N3 to the assignees once per task, and once to `tasks.update` holders if the
  task is still open 2 hours after its due date. Tasks without a due date are never overdue.
- **FR-019**: The system MUST send N4 when an import fails and N9 when it completes, with
  per-outcome row counts.
- **FR-020**: The system MUST raise N5 as a platform alert to the platform owner when a
  guest message fails because the shared WhatsApp connection rejects the platform's
  credentials, at most once per hour while the failure lasts. Hotels have no WhatsApp
  connection of their own (one number serves every hotel), so no hotel user is told.
- **FR-021**: The system MUST send N6 when a voucher email fails for good (after retries).
- **FR-022**: The system MUST send N7 when a user becomes an admin, stops being an admin,
  or the account's ownership changes.
- **FR-023**: The system MUST send N8 when a knowledge document stops indexing because of
  credits or subscription state, and N10 for any other indexing failure.
- **FR-024**: The system MUST send N11 when a new set of AI insights is generated for a
  hotel.
- **FR-025**: The system MUST send N12 and N13 once a day per hotel, in the hotel's
  morning (08:00 hotel local time), and only when there is at least one item to report.
- **FR-026**: The system MUST send N14 when a task is completed by someone other than its
  creator, if the creator is a user (not the AI or the system).
- **FR-027**: The system MUST send N15 to an employee when their staff role is assigned,
  removed or changed, or when the permissions of their role change.
- **FR-028**: The system MUST send N16 to the owner at the start of each billing period
  with the previous period's credits used, top-ups and payments.
- **FR-029**: The system MUST send N17 by email only, to the impersonated user, when a
  support session starts.

**Access control for this feature**

- **FR-030**: Reading and changing one's own email preferences MUST be open to every
  signed-in hotel user, for their own account only. No new staff-role permission is needed.
  No user can read or change another user's preferences, admins and the owner included.

**Documentation**

- **FR-031**: The notification and permission references MUST list every notice kind, its
  recipients' permission, its channels and whether it is mandatory.

### Key Entities

- **Notice kind**: one row of the catalogue. It has a stable identifier, a recipient rule
  (a permission, a named person, admins, or the owner), default channels, whether email
  can be switched off, and whether it is hotel-scoped or account-scoped.
- **Notification**: one delivered notice for one user. It holds the kind, the hotel,
  title, body, a link to the record concerned, read state and time (extends the spec 035
  inbox).
- **Email preference**: per user and notice kind, whether email is on. Missing means the
  kind's default.
- **Delivery marker**: records that a given event already notified a given recipient on a
  channel, for FR-011, and the "already sent" state of N3 and the daily summaries.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: In tests covering every catalogue row, 100% of notices reach exactly the
  users the catalogue names. No user without the required permission or hotel access
  receives one.
- **SC-002**: A guest escalation reaches eligible staff's inbox within 1 minute of being
  recorded, under normal load.
- **SC-003**: Overdue tasks are notified within 15 minutes of their due date.
- **SC-004**: No user receives the same notice twice on the same channel for one event,
  even after the event is reprocessed.
- **SC-005**: A user can change the email setting of any notice they receive with one
  request, and the change applies to the next notice sent.
- **SC-006**: Every event that fails silently today (failed import, failed voucher email,
  knowledge document blocked by billing) produces a notice, and a WhatsApp credential failure
  produces a platform alert, in 100% of test runs.
- **SC-007**: On a day with nothing to report, a hotel's staff receive zero summary
  notices.

## Assumptions

- The spec 035 inbox (list, mark read, mark all read) is reused. Notices gain a hotel and
  a link, and the list gains filters.
- Notices are sent in English (confirmed in Clarifications). To meet the constitution's
  English-and-Arabic rule, every notice text ships in both languages. Arabic is used once a
  platform-wide localization spec adds a user language setting, which does not exist today.
- "Admins" in the fallback means admins who can reach the hotel, the owner included.
- The 2-hour escalation of overdue tasks to supervisors, the 15-minute overdue check and the
  08:00 summary time are fixed defaults in this version, not settings per hotel.
- Real-time push (a live badge with no page refresh), SMS, WhatsApp to staff and mobile
  push are out of scope. The frontend reads the inbox as it does today.
- Maintenance requests already create a task routed to the maintenance team, which sends
  E1. No separate "maintenance reported" notice is added.
- "WhatsApp connection down" means sends rejected because of the platform's shared
  credentials (for example, a revoked token), not one guest's number failing. Found during
  planning: every hotel shares one WhatsApp number, so N5 is a platform alert.
- Platform alerts to the platform owner, welcome and invitation emails, and guest-facing
  emails are unchanged.
- No production data exists yet (dev stage), so existing email-only notices need no
  back-filling into inboxes.
