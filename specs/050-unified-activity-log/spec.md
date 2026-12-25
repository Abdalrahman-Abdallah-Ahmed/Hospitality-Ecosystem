# Feature Specification: Unified Activity Log

**Feature Branch**: `050-unified-activity-log`

**Created**: 2026-12-25

**Status**: Draft

**Input**: User description: "need to gather all the logs from the system and add it to 1 screen with some filters, the other apis shows the log based on type and id, and the ai activity one alse be retired and replaced with one source of logs as i mentioned"

## Background

Today a hotel's activity is split across two places. A record's change history can be read only by someone who already knows which record to open. What the AI did is on a separate AI activity screen. Nobody can ask "what happened in my hotel yesterday?" or "what did this employee do?" in one place. Some changes, such as creating or deleting a staff user, are not recorded at all.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - See everything that happened in the hotel (Priority: P1)

A hotel admin opens one screen and sees every recorded action in the hotel they are working in, newest first, whether a staff member, the AI, a guest-facing process or the system did it. Each entry says who acted, what they did, which record it affected, when, and how it ended.

**Why this priority**: This is the core request. Without it, the admin must know a record in advance to see its history.

**Independent Test**: Have a staff member, an AI agent and a scheduled process each change a record, then open the screen and confirm all three appear, in time order.

**Acceptance Scenarios**:

1. **Given** actions by staff, the AI and the system, **When** the admin opens the activity log, **Then** all of them appear in one list, newest first, a page at a time.
2. **Given** an entry that changed a record, **When** the admin opens the entry, **Then** they see the recorded fields with their old and new values.
3. **Given** two hotels in one account, **When** the admin works in the first, **Then** no entry of the second appears.
4. **Given** a record that has since been deleted, **When** the admin views its entries, **Then** they are still listed.
5. **Given** an action a super admin took while impersonating a hotel user, **When** the admin views it, **Then** it names the super admin and the impersonated user, without the super admin's contact details or IP address.

---

### User Story 2 - Narrow the log with filters (Priority: P1)

The admin narrows the list to answer a question, such as "what did this employee do last week?" or "which bookings were cancelled today?".

**Why this priority**: A busy hotel produces too many entries to read without filters.

**Independent Test**: With a mixed set of entries, apply each filter alone and then combined, and confirm only matching entries appear.

**Acceptance Scenarios**:

1. **Given** entries by several people, **When** the admin filters by one person, **Then** only that person's entries appear.
2. **Given** a date range, **When** it is applied, **Then** entries from both end dates are included, using the hotel's local time.
3. **Given** several filters, **When** they are applied together, **Then** only entries matching all of them appear.
4. **Given** filters that match nothing, **When** they are applied, **Then** an empty list is shown, not an error.
5. **Given** an unknown filter value, **When** it is submitted, **Then** the admin is told which filter is wrong.

---

### User Story 3 - Follow AI actions in the same log (Priority: P2)

The admin uses the same screen for everything the old AI activity screen showed: AI runs, changes the AI made or tried to make, and offers and messages to guests. They pick one "AI activity only" filter to see just the AI's entries. The old AI activity screen is then removed.

**Why this priority**: It delivers the "one source" goal, but depends on the unified list existing first.

**Independent Test**: Compare the old AI activity list with the unified log filtered to AI for the same period, and confirm nothing is missing or shown twice.

**Acceptance Scenarios**:

1. **Given** the AI created a booking, **When** the admin views the log, **Then** that action appears once, with the AI agent, the person it acted for and the field changes together.
2. **Given** the AI attempted a change that was refused or failed, **When** the admin views the log, **Then** the attempt appears with its result and reason.
3. **Given** an AI run that made several changes, **When** the admin filters by that run, **Then** the run and all its actions appear.
4. **Given** AI entries recorded before this feature, **When** the admin views that period, **Then** they appear in the unified log.
5. **Given** the unified log is live, **When** the old AI activity list is requested, **Then** it is no longer available.
6. **Given** the admin wants only the AI's work, **When** they turn on the "AI activity only" filter, **Then** every AI entry of any category appears and nothing else, and the AI filters (category, agent, tool) become available.
7. **Given** the menu, **When** an admin opens it, **Then** it has one "Activity log" item and no "AI Activity" item.
8. **Given** a saved link to the old screen or the link on a conversation page, **When** an admin follows it, **Then** the activity log opens with "AI activity only" on and the same conversation or run selected.

---

### User Story 4 - No unrecorded staff actions (Priority: P2)

The admin can trust that changes made by staff are in the log, including those not recorded today: creating, editing and deleting users, teams, task and activity categories, hotel policies and the hotel's own record.

**Why this priority**: A log called "everything" that omits staff account changes is misleading.

**Independent Test**: Make each kind of change as ordinary staff and confirm each produces one entry.

**Acceptance Scenarios**:

1. **Given** an admin creates, edits or deletes a user, **When** the log is viewed, **Then** the action, the actor and the affected user appear.
2. **Given** a password is part of a change, **When** the entry is viewed, **Then** it shows no password, hash or token.
3. **Given** a staff member signs in, signs out, or enters a wrong password, **When** the log is viewed, **Then** each event appears with its time and result.
4. **Given** the owner changes an account-wide setting, **When** an admin of any hotel in the account views the log, **Then** the change appears, marked as account-wide.

---

### User Story 5 - Keep the history of one record (Priority: P2)

A user who may read record history opens a guest, reservation, task or sale and expands its history without leaving it, as they do today.

**Why this priority**: The panel is in daily use and must survive the move to one source.

**Independent Test**: Change a reservation, expand its history, and confirm the change is there and matches the unified log.

**Acceptance Scenarios**:

1. **Given** a changed reservation, **When** a user with the history permission expands its history, **Then** they see the same recorded change the unified log shows for it.
2. **Given** an employee with the history permission, **When** they request the unified log, **Then** they are refused, while record history still works for them.

### Edge Cases

- The person who acted, or the affected record, no longer exists: the entry remains and shows what is still known.
- Several entries share the same time: they keep a stable order, with none skipped or repeated between pages.
- A bulk import: one summary entry appears, not one per imported row.
- A single change has both a record-change entry and an AI entry: it is shown once.
- An AI action changes several records: each changed record has its own entry and can be found by its own record filter.
- Deleting a team that the hotel uses as a default: the deletion is one entry and the change to the hotel is another, because two records changed.
- Staff edit a task that the AI wrote: the AI's text is still not shown.
- A super admin ends an impersonation session: it is not recorded as the user signing out.
- An account-wide setting changes in an account with several hotels: it appears once in each hotel's log.
- A platform action by a super admin that belongs to no hotel: it never appears in a hotel's log.
- A failed sign-in with an email that matches no account: nothing is recorded in any hotel's log.
- Repeated failed sign-ins: each attempt the system checks is recorded; attempts stopped by the sign-in rate limit are not.
- Saving a record with no real change: no entry is created.

## Requirements *(mandatory)*

### Functional Requirements

**The log**

- **FR-001**: The system MUST provide one list of all recorded activity of the hotel the user is working in.
- **FR-001a**: With no filter applied, the list MUST show every entry, including AI runs that changed nothing. No entry type may be hidden by default.
- **FR-002**: The list MUST be ordered newest first, in pages, with a stable order for entries at the same time.
- **FR-003**: Each entry MUST show the time, the actor and actor kind (person, AI, system or import), the action, the affected record, and the result. It MUST show the reason and field changes where they were recorded.
- **FR-004**: Each entry MUST identify its affected record by a readable name when one is available, not only by an identifier.
- **FR-005**: Entries MUST be read-only: no user can edit or delete one.

**Filters**

- **FR-006**: Users MUST be able to filter by person, actor kind, action, record type, a specific record, result and date range. From an entry, they MUST be able to filter by its record or its person in one step, without knowing an identifier.
- **FR-007**: Users MUST be able to filter AI entries by category (run, change, guest outreach), agent, tool, conversation, AI run and the person or guest acted for.
- **FR-007a**: The screen MUST offer one "AI activity only" filter that shows all AI entries and no others. The AI filters in FR-007 MUST appear when it is on. Turning it off MUST clear them.
- **FR-008**: Filters MUST combine, and dates MUST be inclusive and in the hotel's local time.
- **FR-009**: The system MUST supply the available filter choices, so the screen does not keep its own copy.

**One source**

- **FR-010**: The unified log MUST contain everything the AI activity list shows today, including token usage, tool choice and guard details on AI runs. The one exception is the "records changed" count, which is dropped because each changed record is its own entry.
- **FR-011**: The system MUST keep one source of activity records. Existing AI activity entries MUST be carried into it.
- **FR-012**: Each changed record MUST have one entry per change, never two entries for the same change. This applies to everything recorded from release. Answers to AI offers recorded earlier may still show twice.
- **FR-013**: The separate AI activity screen, its menu item and its list MUST be removed once the unified log covers them. Links to the old screen MUST open the unified log with "AI activity only" on and the same filters.
- **FR-014**: The history of one record, shown inside that record's own window, MUST stay available and MUST read from the same single source as the unified log. Who can read it does not change.

**Coverage**

- **FR-015**: The system MUST record the creation, change and deletion of users, teams, task categories, activity categories, hotel policies and the hotel's own record, when made on the hotel side by a person, the AI or an impersonation session. Changes a super admin makes from the platform side stay in the platform's own records.
- **FR-015a**: The system MUST record each staff sign-in, sign-out and failed sign-in attempt, including a failed second step of a two-factor sign-in, in the hotel the user belongs to. A failed attempt MUST be recorded only when the email matches an existing staff account, MUST NOT contain the password or code tried, and MUST NOT change what the person signing in is told.
- **FR-016**: Every action recorded today MUST continue to be recorded.

**Access and privacy**

- **FR-017**: Only hotel admins MUST be able to read the unified log and its filter choices. An employee MUST be refused whatever their staff role grants, including the existing history permission.
- **FR-018**: No entry of another hotel, or of the platform itself, may ever be visible. The one exception is FR-018a.
- **FR-018a**: A change to an account-wide setting MUST appear in the log of every hotel in that account, marked as account-wide, and in no hotel of another account.
- **FR-019**: Entries MUST NOT contain passwords, hashes, tokens, message text, prompts, AI output or guest memory content. Where older records or the history of one record hold such text, the unified log MUST leave it out and name the field. This depends on who wrote the text, not on who made the entry.
- **FR-020**: Hotel users MUST NOT see what the AI cost the platform.
- **FR-021**: Entries by a super admin MUST hide their contact details and IP address.

### Key Entities

- **Activity entry**: One thing that happened in a hotel: when, who did it, what the action was, the affected record, the result, the reason and the changed fields. It cannot be altered.
- **AI details**: Extra facts on an entry made by the AI: category, agent, tool, run, conversation, person or guest acted for, and usage.
- **Actor**: The person, AI agent, system process or import responsible for an entry.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: An admin can find out who changed a given record, and when, in under 30 seconds without knowing its identifier.
- **SC-002**: 100% of the entries available in the old AI activity list can be found in the unified log, with none shown twice, apart from the older answers named in FR-012.
- **SC-003**: Every staff action listed in FR-015 and FR-015a produces exactly one entry for each record it changes. Turning guest memories on or off also keeps its existing separate entry, which record history relies on.
- **SC-004**: A page of results appears within 2 seconds for a hotel with 1 million entries, with any single filter applied.
- **SC-005**: No entry from another hotel or the platform, other than account-wide settings changes of the same account, is visible in any tested combination of filters.
- **SC-006**: Admins have one activity screen instead of two.

## Clarifications

### Session 2026-12-25

- Q: Is the history of one record kept or retired? → A: Kept, reading the same single source.
- Q: Who can read the unified log? → A: Hotel admins only. Employees with the history permission keep record history but lose the AI activity screen.
- Q: Are routine AI runs listed by default? → A: Yes. With no filter applied, the log shows everything, including AI runs that changed nothing.
- Q: Are staff sign-ins recorded? → A: Yes: sign-ins, sign-outs and failed attempts on an existing staff account.
- Q: Does a hotel's log show actions made outside that hotel? → A: Account-wide settings changes only, in every hotel of the account. Super admin platform actions stay out.
- Q: What happens to the AI activity screen? → A: It is removed. Its content moves to the activity log, behind an "AI activity only" filter.

## Assumptions

- "Logs" means the business activity trail: who did what in the hotel. Technical error logs, message delivery records, AI cost records and billing ledgers are out of scope.
- The screen is for hotel users. A cross-account log for super admins is out of scope; they can see a hotel's log by impersonating one of its users.
- The log covers one hotel at a time, like the other hotel screens.
- Conversation history stays separate, as the project constitution requires. The log may point to a conversation but never contains its text.
- Entries are kept indefinitely, as today. Export and free-text search are out of scope.
- Actions never recorded in the past cannot be recovered. Coverage under FR-015 and FR-015a starts when the feature is released.
- The system has only test data today, so the old list can be removed without a transition period.
- The backend supplies the log and its filter choices. The screen itself is built in the separate frontend project, which must switch before the old list is removed.
