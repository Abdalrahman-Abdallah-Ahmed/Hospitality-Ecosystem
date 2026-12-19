# Feature Specification: Advisor Conversation History

**Feature Branch**: `043-advisor-conversation-history`

**Created**: 2026-12-14

**Status**: Done, on `main` since 2026-12-17

**Input**: User description: "for the advisor agent the need the pass to the front end the conversations ids to be showen as a history and make the admin able to continue on a conversation if needed"

## Context

A hotel admin talks to the AI Advisor from the dashboard. Each chat is saved as a conversation,
and the admin can already continue one, but only if the screen still holds its reference from
the reply that started it. Once the admin reloads the page, signs in on another device or comes
back the next day, that reference is gone, and every visit starts from a blank chat.

This feature lists the admin's past advisor conversations (reference and title) so the
dashboard can show them as a history. The admin picks one and keeps talking in it, and the
advisor continues with the earlier context. They can also rename a conversation or delete it.
Opening a conversation shows what was said in it and any action still waiting for confirmation
(User Story 4, added after the rest was built).

**Who uses it**: hotel admins using the Advisor in the dashboard. The frontend team builds the
history panel from the new list.

## Clarifications

### Session 2026-12-14

- Q: Should the history include search or reading past messages? → A: No.
  It is a list of conversation titles. The admin selects one and continues in it.
- Q: Rename and delete? → A: Yes, both. Delete is a soft delete.

### Session 2026-12-15

- Q: Opening an old conversation shows no messages. Should past messages be readable after all?
  → A: Yes, including actions still waiting for confirmation (User Story 4). This replaces the
  2026-12-14 answer on reading. Search stays out. Specify only; do not build yet.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - See past advisor conversations (Priority: P1)

An admin opens the Advisor screen and sees a list of their earlier conversations in the hotel
they are working in. Each entry shows the conversation's title (taken from how it started) and
when it was last active. The most recently active conversation is at the top. A long history
comes in pages.

**Why this priority**: without the list there is nothing to select and continue.

**Independent Test**: an admin with three advisor conversations in their hotel asks for the
list and gets exactly those three, newest activity first, each with its reference and title.

**Acceptance Scenarios**:

1. **Given** an admin has had three advisor conversations in Hotel A, **When** they open the
   history, **Then** they see the three conversations, the most recently active first.
2. **Given** an admin has never used the Advisor, **When** they open the history, **Then** they
   see an empty list, not an error.
3. **Given** an admin has more conversations than fit on one page, **When** they open the
   history, **Then** they get the first page and can ask for the next one.
4. **Given** an admin works in Hotel A and also has conversations in Hotel B, **When** they open
   the history while working in Hotel A, **Then** only the Hotel A conversations are listed.
5. **Given** another admin of the same hotel has advisor conversations, **When** the first admin
   opens the history, **Then** none of the other admin's conversations are listed.

---

### User Story 2 - Continue a selected conversation (Priority: P1)

The admin selects a conversation from the history and types a new message. The advisor answers
in that same conversation, taking the earlier exchange into account, and the conversation moves
to the top of the history.

**Why this priority**: this is the outcome the request asks for.

**Independent Test**: pick yesterday's conversation from the history, send "and for next
week?", and get a reply that builds on yesterday's question; the conversation is now first in
the history.

**Acceptance Scenarios**:

1. **Given** a conversation selected from the history, **When** the admin sends a message in it,
   **Then** the advisor replies in the same conversation, with the earlier messages as context.
2. **Given** the admin continued an older conversation, **When** they open the history again,
   **Then** that conversation is listed first.
3. **Given** the admin's account can no longer use AI (out of credits, read-only subscription,
   spend ceiling reached), **When** they open the history, **Then** the list still loads, and only
   sending a message is refused, as it is today.

---

### User Story 3 - Rename or delete a conversation (Priority: P2)

The admin can give a conversation a clearer title, or delete one they no longer need. A deleted
conversation disappears from the history but is kept on record (soft delete), so the AI
activity log, audit trail and usage records that mention it still make sense.

**Why this priority**: convenient once histories grow. Selecting and continuing a conversation
works without it.

**Independent Test**: rename a conversation and see the new title in the history. Delete
another, see it gone from the history, and get "not found" when sending a message to it.

**Acceptance Scenarios**:

1. **Given** a conversation in the history, **When** the admin renames it, **Then** the history
   shows the new title and the conversation keeps its place and context.
2. **Given** a rename with an empty title or one longer than the allowed length, **When** it is
   sent, **Then** it is refused with a validation error and the title is unchanged.
3. **Given** a conversation in the history, **When** the admin deletes it, **Then** it no longer
   appears in the history, and a message sent to it is refused as not found.
4. **Given** a deleted conversation, **When** the hotel's AI activity log, audit trail or usage
   is viewed, **Then** the records of what the advisor did in it are still there.
5. **Given** a conversation of another admin or another hotel, **When** the admin tries to rename
   or delete it, **Then** they are told it was not found, and nothing changes.

---

### User Story 4 - Read a past conversation when opening it (Priority: P1)

**Status**: built on 2026-12-15, with User Stories 1 to 3. Checked against the real model on 2026-12-17.

When the admin opens a conversation from the history, they see what was said in it: their own
messages and the advisor's replies, in order, with the time of each. If the advisor is still
waiting for them to confirm an action, they see the waiting actions and can confirm or decline
them, as if they had never left.

**Why this priority**: today the conversation opens empty. The advisor remembers the earlier
exchange but the admin can't see it, so they are asked to continue something they can't read. They
can also type "yes" and run actions that are not on their screen.

**Independent Test**: open a conversation with two exchanges, one of which used a tool, and see
the admin's two messages and the advisor's two replies in order, with no tool details. Open another
whose actions are still waiting, see them, and confirm them.

**Acceptance Scenarios**:

1. **Given** a conversation with two exchanges, **When** the admin opens it, **Then** they see
   their two messages and the advisor's two replies in the order they happened, each with its time.
2. **Given** a reply for which the advisor looked up reservations, **When** the admin opens the
   conversation, **Then** they see the reply text only, not the lookup or its raw results.
3. **Given** a conversation longer than one page, **When** the admin opens it, **Then** they get the
   most recent messages first and can ask for older ones.
4. **Given** actions waiting for confirmation that have not expired, **When** the admin opens the
   conversation, **Then** they see each action's summary and when the confirmation expires, and
   can confirm or decline them.
5. **Given** a confirmation that has expired, was answered, or was dropped by a later message,
   **When** the admin opens the conversation, **Then** nothing is shown as waiting.
6. **Given** a conversation of another admin or another hotel, a deleted one, or the admin's
   WhatsApp conversation, **When** the admin tries to open it, **Then** they are told it was not
   found.
7. **Given** an account that can no longer use AI, **When** the admin opens a conversation,
   **Then** it can still be read, and only sending a message is refused.

---

### Edge Cases
- **The admin's WhatsApp conversation**: an admin who uses the Advisor over WhatsApp has one
  conversation for it, kept apart from web chats on purpose, so that a "yes" in one place can
  never confirm an action put to the admin in the other. It is not listed in the dashboard
  history, and it cannot be continued, renamed or deleted from the dashboard: a request that names
  it is refused as not found. Today a chat request that names it is accepted.
- **Continuing a conversation from another hotel**: the admin switches to Hotel B and sends a
  message to a Hotel A conversation. It is refused as not found, as it is today, because the
  advisor's tools work in the hotel of the current request.
- **Waiting confirmations**: if the advisor was waiting for a confirmation in the selected
  conversation, the admin's next message is handled as it is today. A confirm word answers the
  waiting actions, and anything else drops them. The admin sees those
  actions before they answer.
- **The admin's own "yes" or "no"**: an answer to a confirmation, typed or pressed, is not kept as
  a message today. The reopened conversation shows the actions that were asked about and the
  advisor's reply after them. It does not make up the admin's answer.
- **A past confirmation question**: today neither its wording nor, once it is answered, the summary
  of its actions is kept. From this story on, the question is kept as the admin saw it. A question
  asked before that has nothing to show and is left out, unless its actions are still waiting.
- **A fixed reply of the dashboard**: when the advisor produced no text, or asked for too many
  actions at once, the admin saw a fixed sentence that is not kept. Their own message still
  appears, with no reply after it.
- **A message that failed**: a message whose turn ended in an error was never kept, so it does not
  appear.
- **A conversation opened while a reply is running**: it shows what is kept so far. The new message
  and its reply appear once the reply is finished.
- **Messages older than the advisor uses**: the admin can read the whole conversation, but the
  advisor takes only the most recent part into account. Reading older messages doesn't change that.
- **Deleting a conversation with waiting actions**: the waiting actions die with it. They can
  no longer be confirmed, because the conversation can no longer be continued.
- **Deleting a conversation while a reply is running**: the running reply finishes, and the
  conversation stays deleted. It does not reappear in the history.
- **A message waiting behind a running reply when the conversation is deleted**: it is refused as
  not found when its turn comes. If it was a confirmation, the waiting actions do not run.
- **Deleting twice, or renaming a deleted conversation**: refused as not found.
- **Impersonation**: a super admin acting as a hotel admin cannot list that admin's advisor
  conversations, just as they cannot chat as that admin today.
- **Employees**: employees cannot use the Advisor, so they get no history. Their requests are
  refused in the same way as their chat requests.

## Requirements *(mandatory)*

### Functional Requirements

- **FR-001**: An admin MUST be able to list their own advisor conversations in the hotel the
  request works in.
- **FR-002**: Each entry MUST include the conversation's reference (the same one the chat
  already returns and accepts), its title, and when it was created and last active. Nothing
  else is required.
- **FR-003**: The list MUST be ordered by last activity, most recent first, and MUST be
  paginated in the same way as the platform's other lists.
- **FR-004**: The list MUST include only the caller's own dashboard conversations with the
  Advisor. Conversations of other admins, other hotels, other AI agents and the admin's WhatsApp
  conversation MUST NOT appear.
- **FR-005**: Sending a message with a reference taken from the list MUST continue that
  conversation exactly as continuing does today: same ownership check, same context, same
  confirmation, cost and credit rules.
- **FR-006**: Continuing a conversation MUST update its last-activity time, so it moves to the
  top of the list.
- **FR-007**: A dashboard chat request that names the admin's WhatsApp conversation MUST be
  refused as not found.
- **FR-008**: The list MUST apply the same access rules as the chat: admins only, in the hotel the
  request works in, never during an impersonation session, never a super admin's own token.
- **FR-009**: The list MUST keep working when the account cannot use AI, and MUST NOT call the AI
  model or spend credits.
- **FR-010**: The Advisor's API documentation MUST describe the list, rename and delete. The
  frontend MUST receive a changes summary for the history panel.
- **FR-011**: An admin MUST be able to rename one of their own listed conversations. The new
  title MUST be non-empty, trimmed, and at most 50 characters, the same limit automatic titles
  have. Renaming MUST NOT change the conversation's last-activity time or order.
- **FR-012**: An admin MUST be able to delete one of their own listed conversations. Deletion MUST
  be a soft delete: the conversation and its messages stay stored with the time they were
  deleted, and are never shown or continued again. Records elsewhere that name the conversation
  (AI activity log, audit trail, usage) MUST be kept unchanged.
- **FR-013**: A soft-deleted conversation MUST be treated as not found everywhere an admin can
  name it: the list, continuing, rename and delete. This includes a message or confirmation that
  was already waiting behind a running reply when the conversation was deleted.
- **FR-014**: Rename and delete MUST follow the same access rules as the list (FR-008), MUST be
  refused for the WhatsApp conversation, MUST follow the read-only subscription rule like any
  other change, and MUST NOT call the AI model or spend credits.

User Story 4:

- **FR-015**: An admin MUST be able to open one of their own listed conversations and get its
  messages. Each MUST have a reference, who wrote it (the admin or the advisor), its text and its
  time.
- **FR-016**: Messages MUST come in pages that start from the most recent, so a long conversation
  opens at its end and older messages can be loaded. New messages arriving while the admin pages
  back MUST NOT make an older one repeat or go missing.
- **FR-017**: Tool calls, tool results, instructions, guardrail details, cost and token usage MUST
  NOT be returned. A turn that has nothing to read MUST NOT appear as an empty message.
- **FR-018**: A turn that asked for confirmation MUST be readable, showing the summary of each
  action it asked about, in the language of that turn.
- **FR-019**: When actions are still waiting and have not expired, opening the conversation MUST
  return them in the same form as the chat reply does (references, summaries, expiry, language), so
  they can be confirmed or declined through the existing chat request. Otherwise it MUST say
  that nothing is waiting.
- **FR-020**: Opening a conversation MUST follow the same access rules as the list (FR-008), MUST
  answer not found for anything the list would not show, including a deleted conversation and the
  WhatsApp conversation, MUST keep working when the account cannot use AI, and MUST NOT call the
  AI model or spend credits.
- **FR-021**: Opening a conversation MUST NOT change it: not its last-activity time, its place in
  the list, or its waiting actions and their expiry.
- **FR-022**: The Advisor's API documentation MUST describe opening a conversation. The frontend
  MUST receive a changes summary, which replaces the notes saying that past messages are not
  returned.

### Key Entities

- **Advisor conversation**: one chat thread between one admin and the Advisor in one hotel, with
  a reference, a title, a creation time, a last-activity time and, once deleted, a deletion time. It belongs to exactly one admin
  and one hotel.
- **Conversation message** (User Story 4): one thing the admin or the advisor said, with a
  reference, its author, its text and its time.
- **Waiting confirmation** (User Story 4): the actions the advisor asked the admin to confirm,
  each with a summary, and one expiry time 10 minutes after they were asked. At most one set waits
  in a conversation at a time.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: An admin can select and continue any past dashboard conversation without knowing its
  reference beforehand.
- **SC-002**: 100% of conversations selected from the history can be continued, with the advisor
  using the earlier exchange as context.
- **SC-003**: In access tests, no conversation of another admin, another hotel or another agent,
  and no WhatsApp conversation, is ever listed (0 leaks).
- **SC-004**: The history loads in under 1 second for an admin with 500 conversations.
- **SC-005**: Opening the history, renaming and deleting cost 0 AI credits and make 0 model calls.
- **SC-006**: A deleted conversation never appears in the history again and cannot be continued, while 100% of the activity, audit and usage records about it remain.
- **SC-007** (User Story 4): Opening a conversation shows its latest messages in under 1 second,
  for a conversation of 500 messages, at 0 AI credits and 0 model calls.
- **SC-008** (User Story 4): In access tests, no message of another admin, another hotel, a guest, a
  deleted conversation or the WhatsApp conversation, and no tool data, is ever returned (0 leaks).
- **SC-009** (User Story 4): An admin who reloads the page while actions are waiting can still see
  and answer them until they expire.

## Assumptions

- The Advisor stays admin-only, so no new permission is added.
- History is personal: the account owner does not see other admins' conversations.
- The title stays the first words of the opening message. There are no AI-made titles. One small
  change: an automatic title is at most 50 characters in total. Today a shortened one can reach
  53, because "..." is added after the cut, and it could not be saved back through rename.
- Out of scope: search, reading the WhatsApp conversation from the dashboard, restoring a deleted
  conversation, and permanently erasing one.
- Before User Story 4, the frontend showed only what the chat returned from the moment the
  admin continues.
- The list does not mark which conversations have actions waiting. The admin sees them on opening
  the conversation.
- User Story 4 uses what is already kept, with one addition: the confirmation question, as the admin
  saw it. It does not start keeping the admin's answers to those questions.
- Conversations are kept as they are today, with no new retention rule. There is no production
  data yet, so no backfill is planned.
