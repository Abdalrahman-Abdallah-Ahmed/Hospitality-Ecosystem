# Quickstart: Advisor Conversation History

## Prerequisites

```bash
docker compose -f .postgres/compose.yaml up -d
php artisan migrate
```

## Automated validation

```bash
php artisan test tests/Feature/AiPlatform --parallel --processes=4
php artisan test tests/Feature/Concierge --parallel --processes=4   # WhatsApp advisor path (channel lookup)
composer test                                                       # before commit (invariants: entry points, cross-tenant, subscription inventory)
```

The new `AdvisorConversationControllerTest` must prove these scenarios. Each maps to a spec
acceptance scenario:

| # | Scenario | Expected |
| --- | --- | --- |
| 1 | Admin with 3 web conversations in Hotel A lists | 3 rows, newest `last_active_at` first |
| 2 | Admin with none lists | `200`, empty `data` |
| 3 | 25 conversations, `per_page=20` | page 1 has 20 rows, page 2 has 5 |
| 4 | Conversations in Hotel B, request works in Hotel A | only Hotel A rows |
| 5 | Another admin of the same hotel has conversations | none of theirs listed |
| 6 | A guest conversation, the WhatsApp conversation and an eval row exist | none listed |
| 7 | Continue an older conversation via chat (fake agent), then list | it is first |
| 8 | Account out of credits or read-only, list | `200` |
| 9 | Rename | new title, order unchanged |
| 10 | Rename with an empty title or 51 characters | `422`, title unchanged |
| 11 | Delete, then list / rename / delete / chat with that id | absent from the list, `404` on the rest |
| 12 | Delete, then check `ai_activities` and the event log rows for it | still there |
| 13 | Rename or delete another admin's, another hotel's or the WhatsApp conversation | `404`, nothing changes |
| 14 | Employee on all 3 routes | `403` |
| 15 | Impersonation token on all 3 routes | `403` |
| 16 | Read-only subscription, `PATCH` / `DELETE` | `402` |
| 17 | Chat with the WhatsApp conversation id | `404` (was `200`) |
| 18 | WhatsApp message after a web chat was renamed "WhatsApp" | goes to the real WhatsApp conversation |
| 19 | Delete while a confirmation waits behind a running reply | the confirmation gets `404` and its action does not run |

### User Story 4

`AdvisorConversationMessagesTest` must prove these:

| # | Scenario | Expected |
| --- | --- | --- |
| 20 | Open a conversation with two exchanges, one using a tool | 4 messages in reading order, with exactly `id`, `sender`, `text` and `sent_at`; no tool name or result anywhere in the body |
| 21 | 120 messages, `per_page=50` | the latest 50, then two older pages of 50 and 20 with `before`; no message repeated or missing; `has_older` true, true, false |
| 22 | A message is added between page 1 and page 2 | page 2 is the same as it would have been |
| 23 | Paused turn, opened within 10 minutes | the question is the last message; `pending_confirmation` equals the one the chat returned |
| 24 | Confirm using the ids from scenario 23 | `200`, and the next opening shows nothing waiting |
| 25 | Same, opened after 11 minutes | the question is still shown; `pending_confirmation` is `null` |
| 26 | Same, after another message dropped it | `pending_confirmation` is `null` |
| 27 | Answered confirmation, resolved as a real run does (research R15) | the question is still readable |
| 28 | Paused turn that also has model text | only the question is shown |
| 29 | English turn about a guest with an Arabic name | `locale` is `en` |
| 30 | Another admin's, another hotel's, deleted, WhatsApp, guest or unknown id | `404` |
| 31 | `before` set to a message id of another conversation | only this conversation's messages |
| 32 | Employee, impersonation token, super admin's own token | `403` |
| 33 | No credits, read-only, at the spend ceiling | `200`, no model call, no credit spent |
| 34 | Open, then list | `last_active_at` and the order are unchanged |
| 35 | `before=abc`, `per_page=0`, `per_page=101` | `422` |
| 36 | 500 messages | under 1 second, one query for the messages |

In `AdvisorConfirmationTest`: saving the question leaves the other `meta` keys in place, and the
history sent to the model on the next turn doesn't contain it.

## Manual check (local API)

1. Log in as a seeded admin and send two chats to `POST /api/ai-advisor/chat` without
   `conversation_id`. Note both ids.
2. `GET /api/ai-advisor/conversations`: both are listed, the second first.
3. Send a chat with the first id, then list again: the first is now on top.
4. `PATCH` the second with `{"title":"Renamed"}`: the order does not change.
5. `DELETE` the first, then list: only "Renamed" remains. A chat with the deleted id returns `404`.

6. **User Story 4**: ask the advisor to cancel a test reservation, then `GET` that conversation. The
   question is the last message and `pending_confirmation` is set. Answer with `decision: decline`,
   then `GET` again. The question is still there, followed by the advisor's reply. This one needs a
   real model call, because the fake model doesn't resolve actions.

## Docs to check

- `docs/ai-advisor-chat-api-documentation.md` has a "Conversation history" section matching
  [contracts/advisor-conversations-api.md](contracts/advisor-conversations-api.md).
- `docs/latest-changes-2026-12-15.md` tells the frontend about the 3 routes and the WhatsApp id
  now returning `404` on the chat.
