# Feature Specification: Super Admin Event Log

**Feature Branch**: `054-superadmin-event-log`

**Created**: 2026-12-28

**Status**: Draft

**Input**: User description: "build the super admin event-log api spec"

## Background

The platform already records what super admins do (accounts, hotels, users, suspensions, impersonation) and what happens in billing (plans, subscriptions, orders, credits). Nobody can read these records. A hotel's activity log (spec 050) deliberately leaves them out, and it refuses a super admin. Super admin sign-ins are not recorded at all.

This feature gives super admins one read-only log of platform events. A hotel's own events stay out: to read those, a super admin impersonates one of the hotel's admins, as today.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - See what happened on the platform (Priority: P1)

A super admin opens the platform log and sees every platform event, newest first: who acted, what they did, which record it affected, which account it concerns, when, and what changed.

**Why this priority**: This is the core request. The events exist today, but nobody can read them.

**Independent Test**: Suspend an account, edit a user and publish a plan version as a super admin, then open the log and confirm all three appear in time order with readable names.

**Acceptance Scenarios**:

1. **Given** platform actions by two super admins, **When** either opens the log, **Then** both sets of actions appear in one list, newest first, a page at a time.
2. **Given** a suspended account, **When** the super admin views the entry, **Then** it shows the reason given.
3. **Given** an edited hotel, **When** the super admin views the entry, **Then** it shows the changed fields with their old and new values.
4. **Given** a subscription that expired on its own, **When** the super admin views the log, **Then** the entry names the system as the actor.
5. **Given** a hotel employee, a hotel admin, an account owner, or a super admin's impersonation session, **When** the log is requested, **Then** it is refused.
6. **Given** a guest booking made in a hotel, **When** the super admin views the log, **Then** that event does not appear.

---

### User Story 2 - Find specific events (Priority: P1)

A super admin narrows the log to answer a question, such as "what happened to this account last month?" or "whose sessions did this super admin open?".

**Why this priority**: The log covers every account, so without filters it cannot answer a question about one of them.

**Independent Test**: Create events for two accounts by two actors on different days, then confirm each filter, and a combination of them, returns exactly the matching entries.

**Acceptance Scenarios**:

1. **Given** events on an account, its hotels, its users and its billing, **When** the super admin filters by that account, **Then** all of them appear and no other account's do.
2. **Given** several actors, **When** the super admin filters by one person, **Then** only entries where that person acted appear.
3. **Given** events of several kinds, **When** the super admin filters by one or more actions, **Then** only those appear.
4. **Given** a date range, **When** it is applied, **Then** both the first and last day are included.
5. **Given** the log is opened, **When** the filter choices are requested, **Then** the actions, record types, results and people offered come from the system, with names in the reader's language.

---

### User Story 3 - See who entered the platform (Priority: P2)

A super admin can see sign-ins, sign-outs and failed sign-in attempts on super admin accounts.

**Why this priority**: These accounts can reach every hotel's data, so an unexpected sign-in matters most here. The log is useful without it.

**Independent Test**: Sign in, sign out and enter a wrong password as a super admin, then confirm three entries with the right results.

**Acceptance Scenarios**:

1. **Given** a super admin signs in or signs out, **When** the log is viewed, **Then** one entry shows the person, the time and the IP address.
2. **Given** a wrong password or wrong second-step code on a super admin account, **When** the log is viewed, **Then** a failed entry names the account that was tried and has no actor.
3. **Given** an email that matches no account, **When** a sign-in fails, **Then** nothing is recorded.
4. **Given** a hotel user signs in, **When** the platform log is viewed, **Then** the sign-in does not appear.

### Edge Cases

- The actor or the affected record no longer exists: the entry stays, with the name saved when it was recorded.
- A hotel is moved to another account: earlier entries stay with the account the hotel belonged to at the time. The move itself is listed under the new account and shows both. Filtering by the hotel shows its whole history.
- An event concerns no account, such as publishing a plan or credit rates: it appears in the log and names no account.
- A hotel's own entry has lost its link to the hotel: it must not surface in the platform log.
- An account owner orders credits or pays: the entry is a billing event, so it appears with the owner as actor.
- A super admin acts inside an impersonation session: the changes stay in the hotel's log. The platform log shows only that the session started and ended. A session that runs out of time has no end entry; its start entry shows when it was due to expire.
- Several entries share the same time: their order is stable, with none skipped or repeated between pages.
- A filter value that no entry has, such as an account with no events: the result is an empty list, not an error.
- An entry was recorded before this feature without a saved name or account: it appears with what is known.

## Requirements *(mandatory)*

### Functional Requirements

**The log**

- **FR-001**: The system MUST provide one list of all platform events, across all accounts.
- **FR-002**: Platform events are: super admin actions on accounts, hotels and users; the start and end of impersonation sessions; billing events, whoever or whatever caused them; and the sign-in events in FR-014.
- **FR-003**: The list MUST be ordered newest first, in pages, with a stable order for entries at the same time.
- **FR-004**: Each entry MUST show the time, the action, the result, the actor and actor kind, and the affected record. It MUST show the account concerned, the reason, the field changes and the IP address where they were recorded.
- **FR-005**: Each entry MUST give a readable name for its affected record, including accounts, plans, subscriptions and orders, not only an identifier.
- **FR-006**: An impersonation entry MUST name both the super admin and the user they acted as.
- **FR-007**: Entries MUST be read-only: no one, including a super admin, can edit or delete one.
- **FR-008**: Action, record type and field names MUST be available in the reader's language, in English and Arabic.

**Filters**

- **FR-009**: Super admins MUST be able to filter by account, actor, actor kind, action (one or several), record type, a specific record, result and date range.
- **FR-010**: The account filter MUST return events on the account itself and on its hotels, users, subscription, orders and credits, by the account they belonged to when the event happened.
- **FR-011**: Filters MUST combine. Dates MUST be inclusive and read in UTC, as on the other super admin reports.
- **FR-012**: An invalid filter, such as an unknown record type or an end date before the start date, MUST be refused with a message naming the filter.
- **FR-013**: The system MUST supply the available filter choices, so the screen keeps no copy of its own.

**Coverage**

- **FR-014**: The system MUST record each sign-in, sign-out and failed sign-in attempt on a super admin account, including a failed second step. Recording MUST NOT change what the person signing in is told, or let them learn whether an account exists.
- **FR-015**: Every platform event recorded today MUST continue to be recorded, once per action.

**Access and privacy**

- **FR-016**: Only a super admin using their own access MUST be able to read the log and its filter choices. Everyone else, and any impersonation session, MUST be refused before learning anything about its contents.
- **FR-017**: Hotel events MUST NOT appear in the platform log, with any combination of filters.
- **FR-018**: Platform events MUST NOT appear in any hotel's log, including the new sign-in events.
- **FR-019**: Entries MUST NOT contain passwords, codes, hashes, tokens or message text.

### Key Entities

- **Platform event**: One thing that happened on the platform: when, who or what did it, the action, the affected record, the account concerned if any, the result, the reason and the changed fields. It cannot be altered. It lives in the same single record of activity as hotel events.
- **Actor**: The super admin, account owner or system process responsible.
- **Account concerned**: The customer account the event was about at the time. Some events have none.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: A super admin can find who suspended a given account, when and why, in under 30 seconds.
- **SC-002**: 100% of the platform actions recorded today can be found in the log, each exactly once.
- **SC-003**: No hotel event appears in the platform log, and no platform event in a hotel's log, in any tested combination of filters.
- **SC-004**: A page of results appears within 2 seconds when the record of activity holds 1 million entries, with any single filter applied.
- **SC-005**: Every entry recorded after release shows a readable name for its affected record, in both languages where the name is a system term.
- **SC-006**: Every non-super-admin role and every impersonation session is refused in testing.

## Clarifications

### Session 2026-12-28

- Q: Does the log include hotels' own events? → A: No, platform events only. This was the version proposed to the owner, who then asked for this spec.
- Q: Should super admin sign-ins, sign-outs and failed attempts start being recorded? → A: Yes.

## Assumptions

- Every super admin sees the whole log, including other super admins' actions and IP addresses. There are no levels among super admins today.
- Platform work not recorded as a platform event today, such as editing shared knowledge or a super admin's own preferences, stays out of this version.
- Sign-ins made before release cannot be recovered. The system has only test data, so older entries are not filled in with missing names or accounts.
- Entries are kept indefinitely, as today. Export, free-text search and alerts are out of scope.
- Technical error logs, payment provider events and the credit ledger keep their own views.
- This repository delivers the data. The screen is built by the frontend project from a handoff.
