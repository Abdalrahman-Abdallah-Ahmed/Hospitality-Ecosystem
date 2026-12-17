# Research: Advisor Conversation History

There were no NEEDS CLARIFICATION items in the Technical Context. These are the design questions
that reading the code raised, and how each was settled.

## R1. Where "last active" comes from

- **Decision**: use `agent_conversations.updated_at`.
- **Rationale**: `DatabaseConversationStore` already calls `touchConversation()` on every stored
  user and assistant message (vendor `laravel/ai` `DatabaseConversationStore.php`, lines 84 and
  122). Continuing a conversation therefore moves it to the top with no new code (FR-006). The
  existing index `participant_updated_at_index (participant_type, participant_id, updated_at)`
  already covers most of the query.
- **Alternatives considered**: a `MAX(created_at)` subquery over the messages table, like
  `ConversationQuery` does for guest conversations. Rejected: it is slower, and it isn't needed
  because the store touches the conversation itself.

## R2. How to tell the WhatsApp conversation apart from dashboard chats

- **Decision**: add a nullable `channel` column (values from the existing
  `App\Enums\ConversationChannel`: `web`, `whatsapp`). `AdvisorTurn::startConversation()` stamps
  `web`. `whatsAppConversation()` stamps `whatsapp` and looks it up by `channel` instead of by
  title. The list, rename, delete and the chat's ownership check accept only `channel = web`.
- **Rationale**: today the WhatsApp thread is "the latest conversation titled `WhatsApp`"
  (`AdvisorTurn.php:317`). Two things break that:
  1. A dashboard chat whose first message is "WhatsApp" already gets that title.
  2. With rename, any chat can be renamed "WhatsApp". `whatsAppConversation()` would then pick it
     up, so a "yes" on WhatsApp could confirm actions the admin was shown on the web. Keeping the
     two apart is the reason the separate conversation exists.

  A column makes the distinction independent of the title.
- **Alternatives considered**:
  - Forbid the title "WhatsApp" on rename. Rejected: it leaves case 1 open, and it is fragile
    (other spellings, Arabic).
  - Identify WhatsApp conversations by message metadata. Rejected: it needs a join on every
    lookup.
- **Guest and eval conversations** keep `channel = null` and never appear in the advisor list,
  which also requires the user participant type and `channel = web`.
- **Existing rows**: no backfill (no production data; the dev DB can be refreshed). Old
  dashboard conversations without a channel simply don't appear in the history.

## R3. Soft delete on a package-owned table

- **Decision**: add `deleted_at` with a migration. `App\Models\AdvisorConversation extends
  Laravel\Ai\Models\Conversation` and uses `SoftDeletes`.
- **Rationale**: the package model has no soft deletes, and the package store reads and writes by
  id through the query builder. A subclass keeps the package untouched: its own code ignores
  `deleted_at`, and every app path that names an advisor conversation goes through the subclass.
  The `deleted_at` filter therefore applies where it matters: the list, rename, delete, and the
  chat's ownership check.
- **What still sees a deleted row**: the package store, during a turn that was already running
  when the delete happened. It touches `updated_at`, but nothing clears `deleted_at`, so the
  conversation stays deleted (spec edge case). Guest-conversation code uses the package model and
  never meets advisor rows.
- **Alternatives considered**:
  - A separate `advisor_conversation_states` table. Rejected: it needs an extra join, and splits
    state for no gain.
  - A hard delete. Rejected by the spec and the constitution (conversations are retained).

## R4. Rename must not reorder the list

- **Decision**: save the rename without touching timestamps (`$conversation->timestamps = false`
  around the save, or an update through the query builder).
- **Rationale**: an Eloquent `save()` bumps `updated_at`, which is the list's sort key. FR-011
  says renaming must not change the order.

## R5. Authorization shape

- **Decision**:
  1. Look the conversation up through `AdvisorConversations::for($user)`. This applies the hotel
     scope, filters on participant, `channel = web` and not deleted, and returns `404` when the
     conversation is not found.
  2. Then call `$this->authorize()` on `AdvisorConversationPolicy` (`viewAny`, `update`, `delete`:
     `isAdmin()` and the conversation's `hotel_id` equals `$user->hotel->id`).

  Employees get `403` on every route, like the chat. Impersonation is refused by
  `not_impersonating` before binding. A super admin's own token is refused by `no_super_admin`.
- **Rationale**: the Advisor is admin-only by design (CLAUDE.md access control, point 4).
  `StaffRolePolicy` is the precedent for an admin-only policy. Answering `404` for another
  admin's conversation matches the chat's existing answer and reveals nothing.
- **Order of checks**: for an employee, a `403` comes before any lookup (`viewAny` first), so an
  employee cannot probe whether ids exist.

## R6. Audit

- **Decision**: rename and delete write no event-log entry.
- **Rationale**: they change the admin's personal chat list, not hotel data or anyone else's
  access. The conversation stays stored, with its `deleted_at` as evidence, and the AI activity
  log and audit rows about what the advisor did are unaffected (rule 16). During an impersonation
  session the routes are refused anyway, so `RecordsImpersonatedWrites` does not apply.
- **Alternatives considered**: an `advisor_conversation_deleted` event. It can be added later if
  owners ask for it, but it is noise for now.

## R7. Paging and route shape

- **Decision**:
  - `GET /api/ai-advisor/conversations?page=&per_page=`, with `per_page` from 1 to 100 and a
    default of 20. Sorting is fixed to `updated_at` descending, then `id`.
  - `PATCH /api/ai-advisor/conversations/{conversation}` with body `{ "title": "..." }`.
  - `DELETE /api/ai-advisor/conversations/{conversation}`.
- **Rationale**: the spec rules out search and filters, so `GenericQuery`'s filter, search and
  sort features would only open surface area the spec forbids. The response uses the same
  paginator shape the other lists return through `apiResponse()`. The id tiebreaker keeps paging
  stable when two conversations share a timestamp.
- **Route binding**: the controller resolves `{conversation}` itself, through the scoped service.
  Implicit binding to `AdvisorConversation` would also work, but explicit resolution keeps the
  `404` rule in one place, next to the chat's identical check.

## R8. Title length on rename

- **Decision**: the title is required, a trimmed string, at most 50 characters.
- **Rationale**: one limit for every title, so the frontend can show them all the same way. Today
  `startConversation()` uses `Str::limit(..., 50)`, which adds `...` after the cut and can reach 53
  characters. It is changed to 50 in total, so an automatic title can always be saved back. The column itself is `varchar(255)`.

## R9. A delete that races a waiting message

- **Decision**: `AdvisorTurn::handle()` checks again, once it holds the conversation's lock, that the
  conversation is not soft-deleted. If it is, it throws
  `DomainRuleException('Conversation not found.', 404)` before reading the waiting actions.
- **Rationale**: the chat checks ownership before the turn waits for the lock. A message or confirmation
  queued behind a running reply has already passed that check, so without a second one it would run,
  and could carry out a confirmed action, in a conversation the admin has deleted (FR-013).
- **Scope**: the check only looks for a deleted row. WhatsApp and evaluation conversations are never
  deleted, so their path is unchanged. A reply already running when the delete happens still finishes.
- **Alternatives considered**: make the delete take the same lock. Rejected: the admin would wait for
  a running reply before the delete answers, and a queued message would still run after the delete.

# User Story 4: reading a conversation

Added 2026-12-15. Each point below was checked against the code, not assumed.

## R10. Keeping the confirmation question

- **Finding**: a turn that pauses for confirmation is stored with empty `content`, because the admin
  is shown a question `AdvisorTurn::confirmationPrompt()` builds, not the model's text. Each
  action's summary sits in `approval_state.pending`, and `storeApprovalResults()` in the package
  removes it as soon as the action is confirmed or declined. After that, nothing readable is left.
- **Decision**: when a turn pauses, `AdvisorTurn` adds one key to the paused message's `meta`:
  `advisor_confirmation: { text, locale }`, where `text` is exactly the reply the admin was given.
  The transcript shows that text for the turn. It is written in the same place the reply is built,
  while the conversation's lock is held.
- **Rationale**: the transcript then says what the admin really saw, in the language they saw it.
  `meta` needs no migration, and the package reads only `provider` and `provider_content_blocks`
  from it, so the model is sent exactly the same history as before.
- **Alternatives considered**:
  - Write the question into `content`. Rejected: `content` is replayed to the model, which would
    change the agent's behaviour and need a paid evaluation run.
  - Rebuild the question from `approval_state`. Rejected: it only works until the action is answered.
  - A new column or table. Rejected: more to maintain for one optional text.
- **Also improves**: the waiting block's `locale` is today guessed from the summaries when it is
  rebuilt, so an English turn about a guest with an Arabic name is reported as `ar`. The saved
  `locale` is used when there is one.

## R11. Which stored rows are messages

- **Decision**: a row is shown when it is one of these:
  1. `role = user` with text.
  2. `role = assistant` with text and no `approval_state`.
  3. `role = assistant` with `meta.advisor_confirmation`, shown with that text.
- **Rationale**: an assistant row can carry only tool data, which nobody should read. A paused row
  can also carry model text the admin never saw, because they were shown the question instead. An
  oversized batch that was refused behind the scenes is paused but was never shown, so it has no
  saved question and stays hidden.
- **Guardrails (spec 042)**: the guard runs inside the package's `RememberConversation`, so the
  stored reply is the repaired one the admin saw, and the stored user message is their own words
  without the safety frame. Nothing extra is needed.
- **Not stored, so not shown**: the admin's answer to a confirmation (the package skips the user row
  of a decision), a message whose turn failed, and the two fixed replies for an empty or oversized
  turn.

## R12. Paging

- **Decision**: `GET …/{id}?before=<message id>&per_page=` with `per_page` 1 to 100, default 50.
  Without `before` it returns the latest messages. A page is in reading order (oldest first), and
  `has_older` says whether there are more. The order is the message `id`, a time-ordered UUID, which
  is also the order the package uses.
- **Rationale**: page numbers count from the newest message, so a new one would push every page along
  and repeat a message (FR-016). An id is a fixed point. `created_at` can't order the rows alone: it
  has whole seconds, and a turn stores the admin's message and the reply in the same one.
- **Alternatives considered**: Laravel's `cursorPaginate()`. Rejected: the cursor is opaque, a
  well-formed but wrong one raises a server error, and the frontend already holds the message id.
  Page numbers, as the guest conversation viewer uses: rejected for the reason above. That viewer
  reads from the oldest message, where new ones don't shift pages.

## R13. Waiting confirmations

- **Decision**: a new public `AdvisorTurn::waitingConfirmation(string $conversationId): ?array`
  returns the same block the chat returns (`ids`, `items`, `expires_at`, `locale`), or `null` when
  nothing waits or the 10 minutes have passed. It reuses `pendingPause()`, `withinWindow()` and
  `pendingBlockFromPause()`.
- **Rationale**: the rule for what waits stays in one class. `pendingPause()` alone isn't enough,
  because it also returns an expired pause so that a late "yes" can be refused.
- **What waits is always reported**, even when no question was saved for it (a pause from before this
  change), because a "yes" would run it.
- **Returned on every page**, so the client has one rule. It belongs to the conversation's last
  message: a pause only waits while nothing came after it.

## R14. Route, access and audit

- **Decision**: `GET /api/ai-advisor/conversations/{conversation}` with `not_impersonating`, handled
  by `AdvisorConversationController::show()` through the existing `conversation()` helper, with a
  `view` ability. The id stays a string, as in R7. It is a `GET`, so a read-only account can use it.
- **Response**: `{ conversation, messages, has_older, pending_confirmation }`, the way
  `ConversationController::show()` composes a conversation and its messages.
- **No audit entry**: the guest viewer records an opening because it is a guest's private data. Here
  the admin reads their own words.
- **Sender names**: `admin` and `advisor`. The guest viewer's `ConversationMessageResource` is not
  reused: it names the senders `guest` and `concierge` and adds `proactive` and `attachments`, which
  a dashboard chat doesn't have.

## R15. Testing with a fake model

- **Finding**: the fake model records a decision but never resolves the paused action, so
  `storeApprovalResults()` isn't called and the summaries stay in place. A test that only confirms
  through the chat would pass even without R10.
- **Decision**: the test for an answered confirmation calls the store's `storeApprovalResults()`
  itself, checks that `pending` is now empty, and then opens the conversation.
