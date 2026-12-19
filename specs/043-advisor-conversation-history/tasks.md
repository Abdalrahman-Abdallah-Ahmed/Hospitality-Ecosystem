# Tasks: Advisor Conversation History

**Input**: Design documents from `/specs/043-advisor-conversation-history/`

**Prerequisites**: [plan.md](plan.md), [spec.md](spec.md), [research.md](research.md), [data-model.md](data-model.md), [contracts/advisor-conversations-api.md](contracts/advisor-conversations-api.md), [quickstart.md](quickstart.md)

**Tests**: included. Constitution VIII and CLAUDE.md require tests for tenant isolation, authorization and domain behaviour. Write each story's tests first and see them fail.

**Organization**: Tasks are grouped by user story.

**Progress**: all four user stories are built. User Story 4 was added on 2026-12-15 as Phases 7 and 8 (T033–T052), so finished tasks keep their numbers. All tasks are done; on `main` since 2026-12-17 (f534b7b).

## Format: `[ID] [P?] [Story] Description`

- **[P]**: can run in parallel (different files, no dependency on an unfinished task)
- **[Story]**: the user story the task belongs to (US1, US2, US3, US4)

---

## Phase 1: Setup

**Purpose**: a known-good starting point. No new packages or configuration are needed.

- [X] T001 Start Postgres with `docker compose -f .postgres/compose.yaml up -d`, then run `php artisan test tests/Feature/AiPlatform --parallel --processes=4` and confirm it passes before any change. If Postgres is not reachable, stop and tell the user.

---

## Phase 2: Foundational (Blocking Prerequisites)

**Purpose**: the `channel` and `deleted_at` columns, the model, and the one scoped lookup that all three stories use.

**⚠️ CRITICAL**: no user story work can begin until this phase is complete.

- [X] T002 Create `database/migrations/2026_12_15_000001_add_channel_and_deleted_at_to_agent_conversations.php`. Read the table name from `config('ai.conversations.tables.conversations', 'agent_conversations')`. Add `channel` (`string(20)`, nullable) and `deleted_at` (`softDeletes()`), plus the partial index `advisor_history_index` on `(participant_type, participant_id, hotel_id, channel, updated_at)` `WHERE channel IS NOT NULL AND deleted_at IS NULL`. `down()` drops the index and both columns. No backfill.
- [X] T003 Create `app/Models/AdvisorConversation.php`, extending `Laravel\Ai\Models\Conversation`, with `SoftDeletes` and `App\Concerns\BelongsToHotel`. Set `$guarded = ['*']` with `$fillable = ['title']`, because the parent sets `$guarded = []`. Cast `channel` to `App\Enums\ConversationChannel` and `deleted_at` to `datetime`. Add a docblock saying that rows are created by `AdvisorTurn` through the package store, never through this model. Depends on T002.
- [X] T004 In `tests/Feature/AiPlatform/AiAdvisorControllerTest.php`, add tests that a new web chat is stored with `channel = web` and a title of at most 50 characters, that `whatsAppConversation()` stores `channel = whatsapp`, and that a web chat titled "WhatsApp" is never returned by `whatsAppConversation()`. See them fail before T005. Depends on T003.
- [X] T005 [P] In `app/Services/Ai/AdvisorTurn.php`, give `storeConversation()` a `ConversationChannel $channel` argument and write `channel` in the same `update()` that sets `hotel_id`. `startConversation()` passes `WEB`, and `whatsAppConversation()` passes `WHATSAPP`. Change the `whatsAppConversation()` lookup from `->where('title', self::WHATSAPP_CONVERSATION_TITLE)` to the channel, using `AdvisorConversation::query()` so deleted rows are skipped. Keep the title constant as the stored title and correct its docblock, since the title no longer identifies the conversation. Also make `startConversation()` titles at most 50 characters in total: `Str::limit(…, 50)` adds `...` after 50 characters today, so such a title could not be saved back through rename (T021). Depends on T003.
- [X] T006 [P] Create `app/Services/Ai/AdvisorConversations.php` with `for(User $admin): Builder` and `find(User $admin, string $id): ?AdvisorConversation`. `for()` filters on `participant_type` and `participant_id` (through `Conversation::participantType()` / `participantKey()`), `hotel_id = $admin->hotel->id` and `channel = web`; `SoftDeletes` excludes deleted rows. Every dashboard path that names an advisor conversation goes through this class. Depends on T003.
- [X] T007 [P] Create `app/Policies/AdvisorConversationPolicy.php`, following the admin-only pattern of `app/Policies/StaffRolePolicy.php`. `viewAny` is `isAdmin()`. `update` and `delete` need `isAdmin()`, the conversation's `hotel_id` equal to `$user->hotel?->id`, and the user being its participant. `restore` and `forceDelete` return `false`. Add no `Permission` case and no super admin bypass. Depends on T003.
- [X] T008 [P] In `tests/Pest.php`, add an `AdvisorConversation::class` entry to `tenantOwnedModelFactories()` that builds a `channel = web` row for an admin of the given hotel, so `TenantIsolationTest` and the generic list check in `CrossTenantRouteTest` cover the model. Depends on T003.
- [X] T009 Run `php artisan test tests/Feature/AiPlatform --parallel --processes=4`, then `tests/Feature/Concierge`, then `tests/Feature/Invariants/TenantIsolationTest.php`, one run at a time. Fix anything these changes broke.

**Checkpoint**: conversations carry a channel, and the WhatsApp thread no longer depends on its title.

---

## Phase 3: User Story 1 - See past advisor conversations (Priority: P1) 🎯 MVP

**Goal**: `GET /api/ai-advisor/conversations` returns the admin's own web conversations in the current hotel, newest activity first, in pages.

**Independent Test**: an admin with three conversations gets exactly those three, newest first, each with its id and title.

### Tests for User Story 1

- [X] T010 [US1] Create `tests/Feature/AiPlatform/AdvisorConversationControllerTest.php` (`RefreshDatabase`, API key in `beforeEach`, file-local helpers) with quickstart scenarios 1–6, 8, 14 and 15 for the list:
  - three rows, newest `last_active_at` first, each with exactly `id`, `title`, `created_at` and `last_active_at`
  - an empty list answers `200`
  - 25 rows with `per_page=20` give 20, then 5
  - rows from another hotel, another admin of the same hotel, a guest, the WhatsApp thread and a row with `channel = null` are absent
  - the list still answers `200` with 0 credits, on a read-only subscription and at the spend ceiling, with no model call and no credit spent
  - an employee, an impersonation token and a super admin's own token each get `403`
  - an admin with no hotel gets `403` `You do not belong to any hotel.`
  - `per_page=0` and `per_page=101` get `422`

### Implementation for User Story 1

- [X] T011 [P] [US1] Create `app/Http/Requests/AdvisorConversationIndexRequest.php`, modelled on `ConversationIndexRequest`: `page` is `nullable, integer, min:1`; `per_page` is `nullable, integer, min:1, max:100`. No search, filter or sort parameter.
- [X] T012 [P] [US1] Create `app/Http/Resources/AdvisorConversationResource.php` returning only `id`, `title`, `created_at` and `last_active_at` (from `updated_at`), both times in ISO 8601.
- [X] T013 [US1] Add `list(User $admin, int $perPage): LengthAwarePaginator` to `app/Services/Ai/AdvisorConversations.php`: `for($admin)`, ordered by `updated_at` descending, then `id` descending.
- [X] T014 [US1] Create `app/Http/Controllers/AiPlatform/AdvisorConversationController.php` with `index()`: authorize `viewAny` on `AdvisorConversation::class`, answer `403` `You do not belong to any hotel.` when `$user->hotel` is null, then return `apiResponse('Advisor conversations fetched successfully.', 200, AdvisorConversationResource::collection($page))` with a default `per_page` of 20. Add `GET /ai-advisor/conversations` beside `/ai-advisor/chat` in `routes/api.php`, with `not_impersonating`. Depends on T011–T013.
- [X] T015 [US1] Run `php artisan test tests/Feature/AiPlatform/AdvisorConversationControllerTest.php`, then `tests/Feature/Invariants/CrossTenantRouteTest.php` and `tests/Feature/Invariants/EntryPointInventoryTest.php`. All pass with the new `GET` route.

**Checkpoint**: the frontend can show the history panel.

---

## Phase 4: User Story 2 - Continue a selected conversation (Priority: P1)

**Goal**: an id from the list continues through the existing `POST /api/ai-advisor/chat`, and an id the list would never show is refused as not found.

**Independent Test**: take an older conversation's id from the list, send a message with it, get a reply in the same conversation, and see it first in the list.

### Tests for User Story 2

- [X] T016 [US2] Add to `tests/Feature/AiPlatform/AiAdvisorControllerTest.php`:
  - an older conversation, continued with a faked agent, keeps its id, passes its earlier messages to the agent, and is then first in the list
  - the admin's own WhatsApp conversation id gets `404` `Conversation not found.`, with `message` and with `decision: confirm` (quickstart 17)
  - a conversation from another hotel still gets `404`

### Implementation for User Story 2

- [X] T017 [US2] In `app/Http/Controllers/AiPlatform/AiAdvisorController.php`, replace the inline `Conversation::query()…->exists()` ownership check with `AdvisorConversations::find($user, $conversationId)`, keeping the `404` `Conversation not found.` answer, and remove the unused import. Nothing else in `chat()` changes.
- [X] T018 [US2] Run `php artisan test tests/Feature/AiPlatform --parallel --processes=4`, then `tests/Feature/Core/MultiHotelAccessTest.php`. If a test fails because it inserts a conversation directly and then chats with it, set `channel = web` in that fixture (`atrConversation()` in `tests/Feature/AiPlatform/AdvisorToolRouterTest.php` is a candidate). Never loosen the check.

**Checkpoint**: list and continue work end to end, and the WhatsApp gap (FR-007) is closed.

---

## Phase 5: User Story 3 - Rename or delete a conversation (Priority: P2)

**Goal**: `PATCH` and `DELETE /api/ai-advisor/conversations/{conversation}`, with a soft delete.

**Independent Test**: rename one conversation and see the new title in the same place in the list. Delete another and see it gone from the list, with a chat to it answered `404`.

### Tests for User Story 3

- [X] T019 [US3] Add to `tests/Feature/AiPlatform/AdvisorConversationControllerTest.php` quickstart scenarios 9–16, 18 and 19:
  - a rename returns the new title, with `last_active_at` and the list order unchanged
  - an empty title, a title of only spaces and a 51-character title get `422`, and the stored title is unchanged
  - after a delete, the row and its messages still exist with `deleted_at` set, the list omits it, and `PATCH`, `DELETE` and chat (with `message` and with `decision: confirm`) get `404`
  - `ai_activities`, event log and usage rows that name the deleted conversation are unchanged
  - a delete made while a reply is running leaves the conversation deleted after the reply is stored
  - `AdvisorTurn::handle()` on a conversation deleted after the chat's ownership check gets `404`, with `message` and with `decision: confirm`, and the waiting action does not run
  - the WhatsApp conversation and another admin's conversation get `404` and stay unchanged
  - an employee and an impersonation token get `403`; a read-only subscription gets `402`
  - a web chat renamed "WhatsApp" is not picked up by `whatsAppConversation()`
  - neither route calls the model or spends credits
- [X] T020 [US3] Add a test named `keeps one hotel out of another hotel advisor conversations (spec 043)` to `tests/Feature/Invariants/TenantIsolationTest.php`: list, rename, delete and chat against another hotel's conversation, including one that belongs to the same admin in a second hotel. Expect it absent from the list, `404` on the rest, and the row unchanged.

### Implementation for User Story 3

- [X] T021 [P] [US3] Create `app/Http/Requests/AdvisorConversationUpdateRequest.php`: `title` is "required, string, trimmed, 1–50 characters".
- [X] T022 [US3] Add `rename(AdvisorConversation $conversation, string $title): AdvisorConversation` and `delete(AdvisorConversation $conversation): void` to `app/Services/Ai/AdvisorConversations.php`. `rename()` saves without touching timestamps, because `updated_at` is the list's sort key (research R4). `delete()` is the model's soft delete.
- [X] T023 [US3] In `app/Services/Ai/AdvisorTurn.php`, make `handle()` check, inside the lock's callback and before `turn()`, that the conversation is not soft-deleted (`AdvisorConversation::onlyTrashed()->whereKey($conversationId)->exists()`). If it is, throw `DomainRuleException('Conversation not found.', 404)`, so a message or confirmation that was waiting behind a running reply does not run (research R9). WhatsApp and evaluation conversations are never deleted, so they are unaffected.
- [X] T024 [US3] Add `update()` and `destroy()` to `app/Http/Controllers/AiPlatform/AdvisorConversationController.php`. In this order: authorize `viewAny` (an employee gets `403` before any lookup), check the hotel, look up with `AdvisorConversations::find()` or answer `404` `Conversation not found.`, then authorize `update` / `delete`. Take `{conversation}` as a string, not a bound model. Messages: `Advisor conversation renamed successfully.` with the resource, and `Advisor conversation deleted successfully.` with a `null` body. Add both routes to `routes/api.php` with `not_impersonating`, and without opting out of `subscription_active`. Depends on T021 and T022.
- [X] T025 [US3] In `tests/Inventory/entry_points.php`, list `PATCH api/ai-advisor/conversations/{conversation}` and `DELETE api/ai-advisor/conversations/{conversation}` as `covered_by` the T020 test, because the generic bound-record check cannot drive a string parameter. Depends on T020 and T024.
- [X] T026 [US3] Run `php artisan test tests/Feature/AiPlatform --parallel --processes=4`, then `php artisan test tests/Feature/Invariants --parallel --processes=4`.

**Checkpoint**: all three stories work.

---

## Phase 6: Polish & Cross-Cutting Concerns

- [X] T027 [P] Update `docs/ai-advisor-chat-api-documentation.md`: add a "Conversation history" section for the three routes from `contracts/advisor-conversations-api.md`, with the paging keys copied from a real response. Correct the "single `POST` action" line, the base URL list, the `conversation_id` row (WhatsApp and deleted ids get `404`) and the frontend summary.
- [X] T028 [P] Create `docs/latest-changes-2026-12-15.md` for the frontend: the three routes, the history panel flow (list, select, send `conversation_id` to the chat), the fact that past messages are not returned, and the behaviour change that the WhatsApp conversation id now gets `404` on the chat.
- [X] T029 Check SC-004: with 500 web conversations for one admin, the list answers in under 1 second with one page query and one count query, and `EXPLAIN` on the page query does not scan the whole table. Assert the query count in `tests/Feature/AiPlatform/AdvisorConversationControllerTest.php`.
- [X] T030 Run the `/simplify` skill on the changed files and apply its fixes.
- [X] T031 Run `./vendor/bin/pint`, then `composer test`. Report failures outside this feature instead of editing unrelated code.
- [X] T032 Walk through steps 1–5 of the manual check in `specs/043-advisor-conversation-history/quickstart.md`. Step 1 and step 3 make real model calls, so ask the user before running them. Confirmed working by the user on 2026-12-17.

---

## Phase 7: User Story 4 - Read a past conversation when opening it (Priority: P1)

**Goal**: `GET /api/ai-advisor/conversations/{conversation}` returns the conversation, its messages from the latest back, and any action still waiting for confirmation.

**Independent Test**: open a conversation with two exchanges, one using a tool, and get the four messages in order with no tool details. Open one whose actions are waiting, see them, and confirm them.

### Tests for User Story 4

Write these first and see them fail.

- [X] T033 [US4] Run `php artisan test tests/Feature/AiPlatform --parallel --processes=4` and confirm it passes before any change. If Postgres is not reachable, stop and tell the user.
- [X] T034 [P] [US4] Add to `tests/Feature/AiPlatform/AdvisorConfirmationTest.php`:
  - a paused turn saves `meta.advisor_confirmation` with `text` equal to the `reply` the chat returned and `locale` equal to the one in its `pending_confirmation`, for an English and an Arabic request
  - the other `meta` keys (`provider`, `model`) are still there, and the row's `content` and `approval_state` are unchanged
  - the history the store gives the next turn (`ConversationStore::getLatestConversationMessages()`) doesn't contain the saved text
  - `waitingConfirmation()` returns exactly the block the chat returned, and `null` after 11 minutes, after another message dropped it, and once its actions are resolved
  - an English request about a guest with an Arabic name is reported as `locale: en` by `waitingConfirmation()`
- [X] T035 [P] [US4] Create `tests/Feature/AiPlatform/AdvisorConversationMessagesTest.php` (`RefreshDatabase`, API key in `beforeEach`, `adminWithHotel()`, and `cmaStaffConversation()` plus `channel = web` and `hotel_id` for fixtures) with quickstart scenarios 20–36. In particular:
  - each message has exactly the keys `id`, `sender`, `text`, `sent_at`, and no tool name, argument or result appears anywhere in the body
  - 120 messages with `per_page=50` give 50, 50 and 20 through `before`, none repeated or missing, `has_older` true, true, false, also when a message is added between two pages
  - two messages stored in the same second keep their order
  - rows the admin never saw are absent: an assistant row with blank text, and a paused row with model text but no saved question
  - an answered confirmation is still readable. The fake model never resolves an action, so call `ConversationStore::storeApprovalResults()` in the test and check that `approval_state.pending` is empty before opening (research R15)
  - the ids in `pending_confirmation` are accepted by the chat with `decision: confirm`
  - opening changes neither `updated_at`, the order of the list, nor the paused row
  - `404` for another admin's, another hotel's, deleted, WhatsApp, guest and unknown ids; `403` for an employee, an impersonation token and a super admin's own token; `422` for `before=abc`, `per_page=0` and `per_page=101`
  - `200` with no model call and no credit spent at 0 credits, on a read-only subscription and at the spend ceiling
  - 500 messages open in under 1 second with one query on the messages table for the page
- [X] T036 [P] [US4] In `tests/Feature/Invariants/TenantIsolationTest.php`, add `GET /api/ai-advisor/conversations/{id}` to the loop of `keeps one hotel out of another hotel advisor conversations (spec 043)`, expecting `404`. Also give hotel B's conversation a message and check that passing its id as `before` while opening hotel A's own conversation returns none of hotel B's text.

### Implementation for User Story 4

- [X] T037 [US4] In `app/Services/Ai/AdvisorTurn.php`, where `turn()` handles `hasPendingApprovals()`, save `meta.advisor_confirmation` = `{ text, locale }` on the paused message: the conversation's latest row by `id`. `text` is "exactly the reply the admin was given" and `locale` is "`en` or `ar`". Merge it into the existing `meta` and keep every other key. Never write it to `content`: the package replays `content` to the model (research R10). Put the key name in one constant that T039 also uses.
- [X] T038 [US4] In `app/Services/Ai/AdvisorTurn.php`, add public `waitingConfirmation(string $conversationId): ?array`: the block from `pendingBlockFromPause()` when `pendingPause()` finds one and `withinWindow()` holds, else `null`. Have `pendingPause()` also return the saved `locale`, and have `pendingBlockFromPause()` use it, falling back to `localeOf()` when there is none. Report a pause that has no saved question too, because a "yes" would run it. Run T034's tests. Depends on T037.
- [X] T039 [US4] In `app/Services/Ai/AdvisorConversations.php`, add `messages(AdvisorConversation $conversation, ?string $before, int $perPage)` returning the page and whether older messages exist. Read through `$conversation->messages()`, order by `id` descending, apply `id < $before` when given, fetch one row more than `$perPage` to learn `has_older` without a count query, and return the page oldest first. Keep only the three kinds of row in research R11:
  1. `role = user` with text
  2. `role = assistant` with text and no `approval_state`
  3. `role = assistant` with `meta.advisor_confirmation`

  Filter in the query, not after it, or pages come back short. `meta` is a text column, so cast it to `jsonb`. Depends on T037 for the key.
- [X] T040 [P] [US4] Create `app/Http/Requests/AdvisorConversationShowRequest.php`: `before` is `nullable, uuid`; `per_page` is `nullable, integer, min:1, max:100`.
- [X] T041 [P] [US4] Create `app/Http/Resources/AdvisorMessageResource.php` returning only `id`, `sender` (`admin` for `role = user`, `advisor` for `assistant`), `text` (the saved question when there is one, else `content`) and `sent_at` (`created_at` in ISO 8601).
- [X] T042 [P] [US4] In `app/Policies/AdvisorConversationPolicy.php`, add `view(User $user, AdvisorConversation $conversation): bool` with the same `owns()` rule as `update` and `delete`.
- [X] T043 [US4] In `app/Http/Controllers/AiPlatform/AdvisorConversationController.php`, add `show(AdvisorConversationShowRequest $request, string $conversation, AdvisorTurn $turn)`. Use the existing `conversation()` helper with `view`, then return `apiResponse('Advisor conversation fetched successfully.', 200, …)` with `conversation`, `messages`, `has_older` and `pending_confirmation` as in `contracts/advisor-conversations-api.md`. The default `per_page` is 50. Write no event-log entry (research R14). Update the class docblock. Depends on T038–T042.
- [X] T044 [US4] In `routes/api.php`, add `GET /ai-advisor/conversations/{conversation}` beside the other history routes, with `not_impersonating`. Depends on T043.
- [X] T045 [US4] In `tests/Inventory/entry_points.php`, list `GET api/ai-advisor/conversations/{conversation}` as `covered_by` the same test as `PATCH` and `DELETE`. Depends on T036 and T044.
- [X] T046 [US4] Run, one at a time: `php artisan test tests/Feature/AiPlatform --parallel --processes=4`, `php artisan test tests/Feature/Concierge --parallel --processes=4` (the WhatsApp advisor shares `AdvisorTurn`), `php artisan test tests/Feature/Core/MultiHotelAccessTest.php` and `php artisan test tests/Feature/Invariants --parallel --processes=4`.

**Checkpoint**: an admin can open a past conversation, read it and answer what is waiting.

---

## Phase 8: Polish for User Story 4

- [X] T047 [P] Update `docs/ai-advisor-chat-api-documentation.md`: add "Open a conversation" to the "Conversation History" section from `contracts/advisor-conversations-api.md`, add the route to the base URL list, and replace the two places that say past messages are not returned (the section's introduction and "Summary for the Frontend").
- [X] T048 [P] Add the frontend summary: a `docs/latest-changes-<build date>.md` (or a new section in `docs/latest-changes-2026-12-15.md` if it is built that day) with the new route, how to load older messages with `before`, showing the Confirm / Cancel card from `pending_confirmation` under the last message, and what is not in the messages (the admin's own "yes" or "no"). Correct the "Past messages are not returned" note in `docs/latest-changes-2026-12-15.md`.
- [X] T049 Run the `/simplify` skill on the files changed for User Story 4 and apply its fixes.
- [X] T050 Run `./vendor/bin/pint`, then `composer test`. Report failures outside this feature instead of editing unrelated code.
- [X] T051 Do step 6 of the manual check in `specs/043-advisor-conversation-history/quickstart.md`: the only check that a real confirmation leaves its question readable. It makes real model calls, so ask the user before running it. Done on 2026-12-17: a confirmation answered by the real model kept its question, with the reply after it.
- [X] T052 When User Story 4 is built, set its status to built in `specs/043-advisor-conversation-history/spec.md`, `plan.md`, `quickstart.md` and `contracts/advisor-conversations-api.md`. Then tell the user the frontend needs a new handoff (`/frontend-apply-changes`), because its history panel still opens an empty thread.

---

## Dependencies & Execution Order

### Phase dependencies

- **Setup (T001)** → **Foundational (T002–T009)** → user stories → **Polish (T027–T032)**
- **User Story 4 (T033–T046)** → **its polish (T047–T052)**. Everything it needs from T001–T031 is built.
- Foundational order: T002 → T003 → T004 (tests) → T005, T006, T007, T008 → T009

### User story dependencies

- **US1**: needs Foundational only.
- **US2**: the code (T017) needs Foundational only. Its "moves to the top of the list" test needs US1's `GET`.
- **US3**: adds to US1's controller and test file, so it comes after US1. Its "chat to a deleted conversation gets `404`" test needs US2's T017.

- **US4**: needs US1's service, controller and policy, all built. Order inside it: T033 → T034–T036 (tests) → T037 → T038, T039 → T043 → T044 → T045 → T046. T040–T042 can be done any time before T043.

Recommended order: US1 → US2 → US3 → US4.

### Parallel opportunities

- After T004: T005, T006, T007 and T008 touch different files.
- US1: T011 and T012.
- US3: T021 can be written alongside the tests.
- Polish: T027 and T028.
- US4: the tests T034–T036 (three files), then T040, T041 and T042. T037, T038 and T039 go one after another.
- US4 polish: T047 and T048.
- Never run two test runs at the same time: parallel runs share the worker databases.

---

## Parallel Example: User Story 1

```text
Task: T011 Create app/Http/Requests/AdvisorConversationIndexRequest.php
Task: T012 Create app/Http/Resources/AdvisorConversationResource.php
```

## Parallel Example: User Story 4

```text
Task: T040 Create app/Http/Requests/AdvisorConversationShowRequest.php
Task: T041 Create app/Http/Resources/AdvisorMessageResource.php
Task: T042 Add view to app/Policies/AdvisorConversationPolicy.php
```

---

## Implementation Strategy

### MVP first

1. T001–T009 (Setup and Foundational).
2. T010–T015 (US1). The frontend can show the history.
3. T016–T018 (US2). Ship US1 and US2 together: once the list hands out ids, the chat must already refuse the ones it should not accept.

### Then

4. T019–T026 (US3): rename and delete.
5. T027–T032: docs, speed check, simplify, full test run.

### Next: User Story 4

6. T033–T038: keep the question and work out what waits. Nothing changes for users yet, but questions asked from here on are kept, so deploying this early is useful on its own.
7. T039–T046: open and read a conversation.
8. T047–T052: docs, simplify, full test run, real-model check.

---

## Requirement coverage

| Requirement | Tasks |
| --- | --- |
| FR-001 – FR-004 | T006, T010, T012–T014 |
| FR-005 – FR-007 | T005, T004, T016, T017 |
| FR-008, FR-009 | T007, T010, T014 |
| FR-010 | T027, T028 |
| FR-011 | T005, T019, T021–T024 |
| FR-012, FR-013 | T002, T003, T019, T022, T023, T024 |
| FR-014 | T019, T024 |
| SC-003 | T008, T010, T020, T025 |
| SC-004 | T002, T029 |
| FR-015 | T035, T039, T041, T043 |
| FR-016 | T035, T039, T040 |
| FR-017 | T035, T039, T041 |
| FR-018 | T034, T035, T037, T039, T051 |
| FR-019 | T034, T035, T038, T043 |
| FR-020 | T035, T036, T042–T045 |
| FR-021 | T035 |
| FR-022 | T047, T048 |
| SC-007 | T035, T039 |
| SC-008 | T035, T036 |
| SC-009 | T034, T035, T038 |
