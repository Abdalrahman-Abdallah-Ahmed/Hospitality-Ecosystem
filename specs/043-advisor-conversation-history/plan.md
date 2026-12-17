# Implementation Plan: Advisor Conversation History

**Branch**: `043-advisor-conversation-history` | **Date**: 2026-12-15 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `/specs/043-advisor-conversation-history/spec.md`

**Progress**: all four user stories are built. User Story 4 (open a conversation and read it) was added
to the spec on 2026-12-15 and built the same day. Its parts are marked **US4**.

## Summary

Admins get three new endpoints under `/api/ai-advisor/conversations`:

- `GET` lists the admin's own dashboard advisor conversations in the hotel they are working in,
  newest activity first, with paging.
- `PATCH /{id}` renames a conversation.
- `DELETE /{id}` soft-deletes it.

Continuing a conversation stays on the existing `POST /api/ai-advisor/chat`. Its inline ownership
check is replaced by the same scoped lookup the new endpoints use, so a deleted conversation or
the WhatsApp conversation is answered `404`.

One migration adds `channel` and `deleted_at` to the package's `agent_conversations` table. Today
the WhatsApp conversation is identified by its title, `'WhatsApp'`. That stops working once admins
can rename: a dashboard chat renamed "WhatsApp" would take over the admin's WhatsApp thread. So
`AdvisorTurn` stamps `channel` (`web` or `whatsapp`) when it creates a conversation, and finds the
WhatsApp conversation by channel instead of by title.

A small app model, `AdvisorConversation`, extends the package's `Conversation` and adds
`SoftDeletes` and `BelongsToHotel`. One service, `AdvisorConversations`, scopes it to one admin's
web conversations in one hotel. No AI call and no credits are involved.

**US4** adds one endpoint, `GET /api/ai-advisor/conversations/{id}`. It returns the conversation, one
page of its messages (the latest ones, in reading order) and the actions still waiting for
confirmation. Older messages are loaded with `before=<id of the oldest message shown>`, so a new
message never shifts a page. The messages come from the package's `agent_conversation_messages`
table, filtered to what a person wrote or was told.

One thing has to start being kept. A turn that pauses for confirmation is stored with no text, and
the package removes each action's summary once it is answered. So `AdvisorTurn` saves the question
it showed in the paused message's `meta`. There is no migration, and the model never sees it.

## Technical Context

**Language/Version**: PHP 8.4, Laravel 13

**Primary Dependencies**: `laravel/ai` (conversation store and `Conversation` model), Sanctum

**Storage**: PostgreSQL. The existing `agent_conversations` table gets two new nullable columns
(`channel`, `deleted_at`) and one index. **US4**: no schema change; one new key in the existing
`meta` JSON of `agent_conversation_messages`.

**Testing**: Pest 4 feature tests against real Postgres. New test file
`tests/Feature/AiPlatform/AdvisorConversationControllerTest.php`, plus additions to
`AiAdvisorControllerTest.php` and `TenantIsolationTest.php`.

**Target Platform**: Linux server (JSON API)

**Project Type**: web-service (backend API only; the frontend is a separate repository)

**Performance Goals**: the history page answers in under 1 s for an admin with 500
conversations (SC-004). One indexed query per page. **US4**: a conversation of 500 messages opens in
under 1 s (SC-007), with one message query per page on the existing `conversation_id` index.

**Constraints**:

- No AI call and no credit spend on these endpoints (FR-009, FR-014).
- The package's `agent_conversations` table is shared with guest conversations and evals, and
  must keep working for them.
- Shipped migrations are never edited.
- **US4**: what the model is sent must not change, so no agent evaluation is needed. The saved
  question goes in `meta`, which the package never replays, and not in `content`, which it does.

**Scale/Scope**: 3 routes, 1 migration, 1 model, 1 service, 1 controller, 1 policy, 2 requests,
1 resource, plus changes to `AdvisorTurn` and `AiAdvisorController`. **US4**: 1 route, 1 request,
1 resource, plus changes to the controller, policy, service and `AdvisorTurn`.

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

| Principle / rule | How the design complies | Result |
| --- | --- | --- |
| III. Tenant isolation | `AdvisorConversation` uses `BelongsToHotel`. The service also filters on the request's hotel (`$user->hotel`) and on the participant, so another hotel's or another admin's conversation is never found (`404`). There is a cross-tenant test, and the routes are listed in the entry-point inventory. | Pass |
| IV. Permission-based authorization | The Advisor is in the documented admin-only group (CLAUDE.md, point 4: "AI advisor"), so no `Permission` cases are added. `AdvisorConversationPolicy` follows the admin-only precedent of `StaffRolePolicy` (`isAdmin()` plus the same-hotel check), with no super-admin bypass. `not_impersonating` is on every route. | Pass, as the documented admin-only exception to permission cases; no new exception is created |
| V. AI acts through tools | No AI involvement. | N/A |
| VI. Auditability | Rename and delete are the admin's housekeeping on their own chat list, not hotel data, so they write no event log. The AI activity log and audit rows that name a conversation are untouched (FR-012). | Pass (see research R6) |
| VII. Data integrity | Soft delete only. Conversations are "retained indefinitely for MVP" (Conversations section), and a soft delete keeps them. | Pass |
| VIII. Tested at the domain boundary | Pest tests on real Postgres cover authorization, tenant isolation (`TenantIsolationTest`), validation, the soft delete, and a delete that races a running or waiting reply. | Pass |
| Rule 16: conversation history and AI audit stay separate | Deleting a conversation never touches `ai_activities` or the event log. | Pass |
| Rule 20: existing behaviour preserved | Continuing a conversation keeps working as before. The one behaviour change, refusing the WhatsApp conversation id on the web chat, closes a gap the spec names (FR-007). | Pass |
| Rule 22: reuse before new architecture | Reuses the package model and store, `apiResponse()`, the paging conventions, `BelongsToHotel` and `SoftDeletes`. The new model is a thin subclass, not a parallel table. | Pass |
| API design | Responses go through `apiResponse()` and a Resource, and no internals are exposed (no participant type, no hotel id). | Pass |
| **US4**: III. Tenant isolation | Messages are read only through a conversation found by `AdvisorConversations::find()`, never by message id alone. `before` only narrows that conversation's own messages, so another conversation's message id reveals nothing. | Pass |
| **US4**: IV. Authorization | A `view` ability is added to `AdvisorConversationPolicy`, with the same rule as `update` and `delete`. | Pass, same documented exception |
| **US4**: VI. Auditability | Opening a guest conversation is recorded because it is another person's data. An admin opening their own chat is not, so nothing is recorded. | Pass |
| **US4**: Security and privacy | The Resource lists four fields by name. Tool calls, tool results, usage and raw `meta` are never read into the response. | Pass |
| Subscription read-only (spec 034) | The `GET` passes. `PATCH` and `DELETE` get `402`, as every write does. No opt-out is needed, so nothing is added to `SubscriptionRouteInventoryTest`. | Pass |

**Post-design re-check (after Phase 1)**: all rows still pass. The `channel` column is the only
schema change outside an app-owned table. It is nullable and additive, and the package never
reads it. This is recorded in research R2.

**Re-check for US4**: all rows pass. It adds no table, column, permission or dependency. Its only
write is one key in a JSON column the package ignores (research R10).

## Project Structure

### Documentation (this feature)

```text
specs/043-advisor-conversation-history/
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/
│   └── advisor-conversations-api.md
└── tasks.md             # /speckit-tasks
```

### Source Code (repository root)

```text
database/migrations/
└── 2026_12_15_000001_add_channel_and_deleted_at_to_agent_conversations.php   # new

app/
├── Models/AdvisorConversation.php                         # new: extends Laravel\Ai\Models\Conversation; SoftDeletes, BelongsToHotel
├── Services/Ai/AdvisorConversations.php                   # new: scoped query, list, find, rename, delete
├── Services/Ai/AdvisorTurn.php                            # changed: stamp channel; WhatsApp lookup by channel; titles of at most 50 characters; refuse a deleted conversation inside the lock
├── Policies/AdvisorConversationPolicy.php                 # new: viewAny / update / delete
├── Http/Controllers/AiPlatform/AdvisorConversationController.php   # new: index, update, destroy
├── Http/Controllers/AiPlatform/AiAdvisorController.php    # changed: ownership check through AdvisorConversations::find()
├── Http/Requests/AdvisorConversationIndexRequest.php      # new: page, per_page
├── Http/Requests/AdvisorConversationUpdateRequest.php     # new: title
└── Http/Resources/AdvisorConversationResource.php         # new

routes/api.php                                             # 3 routes beside /ai-advisor/chat, with not_impersonating

tests/
├── Feature/AiPlatform/AdvisorConversationControllerTest.php   # new
├── Feature/AiPlatform/AiAdvisorControllerTest.php             # + channel stamped, WhatsApp found by channel, WhatsApp id refused
├── Feature/Invariants/TenantIsolationTest.php                 # + another hotel's conversations
├── Pest.php                                                   # + AdvisorConversation row factory
└── Inventory/entry_points.php                                 # + PATCH and DELETE (the generic list check drives the GET)

docs/
├── ai-advisor-chat-api-documentation.md                   # + conversation list, rename, delete
└── latest-changes-2026-12-15.md                           # frontend summary (WhatsApp id now 404 on chat)
```

**US4**:

```text
app/
├── Services/Ai/AdvisorConversations.php                   # + messages(): one page of readable messages
├── Services/Ai/AdvisorTurn.php                            # + keep the shown question in meta; waitingConfirmation()
├── Policies/AdvisorConversationPolicy.php                 # + view
├── Http/Controllers/AiPlatform/AdvisorConversationController.php   # + show
├── Http/Requests/AdvisorConversationShowRequest.php       # new: before, per_page
└── Http/Resources/AdvisorMessageResource.php              # new: id, sender, text, sent_at

routes/api.php                                             # + GET /ai-advisor/conversations/{conversation}

tests/
├── Feature/AiPlatform/AdvisorConversationMessagesTest.php # new
├── Feature/AiPlatform/AdvisorConfirmationTest.php         # + the question is kept, and the model is sent the same history
├── Feature/Invariants/TenantIsolationTest.php             # + opening another hotel's conversation
└── Inventory/entry_points.php                             # + the GET with an id

docs/
├── ai-advisor-chat-api-documentation.md                   # + open a conversation; drop "past messages are not returned"
└── latest-changes-<build date>.md                         # frontend summary
```

**Structure Decision**: the code goes in the existing `AiPlatform` module, which already holds
the advisor controller and its tests. No new module is created.

## Complexity Tracking

No violations to justify.
