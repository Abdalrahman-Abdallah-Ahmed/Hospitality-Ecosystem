# Data Model: Advisor Conversation History

## Table change: `agent_conversations` (owned by `laravel/ai`)

New migration `2026_12_15_000001_add_channel_and_deleted_at_to_agent_conversations.php`. Its
table name is read from `config('ai.conversations.tables.conversations')`, as the existing
migrations do.

| Column | Type | Notes |
| --- | --- | --- |
| `channel` | `string(20)`, nullable | `web` or `whatsapp` (`App\Enums\ConversationChannel`). Set only on advisor conversations. Guest and eval rows stay `null`. |
| `deleted_at` | `softDeletes()`, nullable | Soft delete (spec FR-012), the same column type as every other soft-deleted table here. |

New partial index: `advisor_history_index (participant_type, participant_id, hotel_id, channel, updated_at) WHERE channel IS NOT NULL AND deleted_at IS NULL`. Guest and evaluation conversations are not in it, so their frequent `updated_at` writes do not maintain it.
It serves the list query in R1 and R7.

Already present and reused: `id` (string 36), `participant_type`, `participant_id`, `hotel_id`
(nullable, added in `2026_11_07_000002`), `title` (string 255), `created_at`, `updated_at`
(touched on every stored message).

No backfill. Existing rows keep `channel = null` and do not appear in the history.

## Entity: AdvisorConversation

`App\Models\AdvisorConversation extends Laravel\Ai\Models\Conversation`

- Traits: `SoftDeletes`, `BelongsToHotel` (hotel global scope; it never creates rows itself:
  rows are created by `AdvisorTurn` through the package store).
- Casts: `channel` → `ConversationChannel`, `deleted_at` → `datetime`.
- Fillable: `title`.

| Field | Shown to the admin as | Rule |
| --- | --- | --- |
| `id` | `id` | The reference the chat returns and accepts as `conversation_id`. |
| `title` | `title` | 1–50 characters after trimming, on rename. Set from the first message on creation, at most 50 characters including the `...`. |
| `created_at` | `created_at` | — |
| `updated_at` | `last_active_at` | Moves when a message is stored. A rename does not move it (R4). |
| `channel` | not shown | Only `web` rows are listed, renamed, deleted or continued from the dashboard. |
| `deleted_at` | not shown | A soft-deleted row is "not found" everywhere the admin can name it. |
| `participant_type` / `participant_id` | not shown | Must be the calling admin. |
| `hotel_id` | not shown | Must be the hotel the request works in. |

### Which rows the admin can see

A row is visible to the admin, through the list, rename, delete and continuing the chat, only when
all of these hold:

- `participant_type` = the User morph class
- `participant_id` = the admin's id
- `hotel_id` = `$user->hotel->id`
- `channel` = `web`
- `deleted_at` is null

### Lifecycle

```text
(created by first chat message, channel=web) ──► active ──rename──► active (same order)
                                                   │  ▲
                                                   │  └── chat message: updated_at moves, goes to top
                                                   └──delete──► deleted (deleted_at set; never shown, continued, renamed or deleted again)
```

The WhatsApp conversation (`channel = whatsapp`) is created and continued only by the WhatsApp
path. The dashboard never shows it and never accepts it.

## Changed behaviour in `AdvisorTurn`

| Method | Before | After |
| --- | --- | --- |
| `handle()` | Waits for the conversation's lock, then runs the turn. | Once it holds the lock, refuses a soft-deleted conversation with `404` before anything runs (research R9). |
| `startConversation()` | Stores the title (up to 53 characters with `...`) and `hotel_id`. | Also stores `channel = web`, and the title is at most 50 characters in total. |
| `whatsAppConversation()` | Finds the latest row titled `WhatsApp`. | Finds the latest row with `channel = whatsapp` and not deleted. Stores `channel = whatsapp` on creation. The title stays `WhatsApp` for display elsewhere. |
| `storeConversation()` | Updates `hotel_id` after the store call. | Updates `hotel_id` and `channel` in the same statement. |

# User Story 4: reading a conversation

No migration. The messages are the package's `agent_conversation_messages` rows.

## Message row: what is used

| Column | Used for |
| --- | --- |
| `id` | Shown as `id`. Time-ordered, so it is also the order and the paging point (R12). |
| `conversation_id` | Always the conversation already found for this admin. Indexed. |
| `role` | `user` is shown as sender `admin`, `assistant` as `advisor`. |
| `content` | Shown as `text`, except for a confirmation question. |
| `approval_state` | Set on a turn that paused. Decides what waits, and hides model text the admin never saw (R11). Never returned. |
| `meta` | New key below. The rest is never returned. |
| `created_at` | Shown as `sent_at`. |
| `tool_calls`, `tool_results`, `usage`, `agent`, `attachments` | Never returned. `tool_calls` is read only to name the tool of a waiting action, as the chat reply does. |

## New key: `meta.advisor_confirmation`

Written by `AdvisorTurn` on the paused message when a turn is put to the admin for confirmation.

| Field | Type | Rule |
| --- | --- | --- |
| `text` | string | Exactly the reply the admin was given. |
| `locale` | `en` or `ar` | The language of that turn. |

The other keys of `meta` are kept. It is written on WhatsApp turns too, because both use the same
code, but those are never opened from the dashboard.

## Waiting confirmation

Not stored on its own. It is worked out from the last message each time (R13):

```text
last message is a paused advisor turn ──no──► null
        │ yes
its actions are still unanswered ──no──► null
        │ yes
asked 10 minutes ago or less ──no──► null
        │ yes
{ ids, items: [{ id, tool, summary }], expires_at, locale }
```

## Changed behaviour in `AdvisorTurn` (User Story 4)

| Method | Change |
| --- | --- |
| `turn()` | On a pause, saves the question it returns in the paused message's `meta`. The reply is unchanged. |
| `waitingConfirmation()` | New and public: the block above, or `null`. |
| `pendingPause()` / `pendingBlockFromPause()` | Use the saved `locale` when there is one, else guess it as today. |
