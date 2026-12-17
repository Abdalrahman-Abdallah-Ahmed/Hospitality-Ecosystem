# Contract: Advisor Conversations API

All routes sit in the tenant group beside `POST /api/ai-advisor/chat`:

- Middleware: `api.key → auth:sanctum → … → hotel_choice → no_super_admin → subscription_active`,
  plus `not_impersonating` on every route.
- Headers: `X-API-KEY`, `Authorization: Bearer {token}`, `Accept: application/json`, and
  optionally `X-Hotel-Id`.

## Common refusals

| Case | Status | Message |
| --- | --- | --- |
| Employee | 403 | `This action is unauthorized.` |
| Admin with no hotel | 403 | `You do not belong to any hotel.` |
| Super admin's own token | 403 | `Super admins use /api/superadmin.` |
| Impersonation token | 403 | (the existing `not_impersonating` answer) |
| Conversation that is another admin's, another hotel's, the WhatsApp one, deleted, or does not exist | 404 | `Conversation not found.` |
| `PATCH` / `DELETE` on a read-only subscription | 402 | (the existing `subscription_active` answer) |

## GET /api/ai-advisor/conversations

Query parameters:

| Param | Rule | Default |
| --- | --- | --- |
| `page` | integer ≥ 1 | 1 |
| `per_page` | integer 1–100 | 20 |

Results are ordered by `last_active_at` descending, then `id`. There is no search, filter or sort
parameter.

`200`:

```json
{
  "message": "Advisor conversations fetched successfully.",
  "code": 200,
  "body": {
    "data": [
      {
        "id": "01977e3a-2b1c-7000-9000-abcdef123456",
        "title": "How busy are we next weekend?",
        "created_at": "2026-12-14T09:12:03+00:00",
        "last_active_at": "2026-12-15T08:40:11+00:00"
      }
    ],
    "meta": { "current_page": 1, "per_page": 20, "total": 1, "last_page": 1 }
  }
}
```

The paging keys follow whatever the other paginated `apiResponse()` lists return. The
implementation copies that shape exactly rather than this example. An admin with no
conversations gets `data: []`.

The list works when AI is unavailable (no credits, spend ceiling, read-only subscription). It never
calls the model.

## GET /api/ai-advisor/conversations/{id}

Opens one conversation: its messages and any action still waiting for confirmation.

| Param | Rule | Default |
| --- | --- | --- |
| `before` | optional UUID: the id of the oldest message already shown. Returns the messages before it. | none: the latest messages |
| `per_page` | integer 1–100 | 50 |

`200`:

```json
{
  "message": "Advisor conversation fetched successfully.",
  "code": 200,
  "body": {
    "conversation": {
      "id": "01977e3a-2b1c-7000-9000-abcdef123456",
      "title": "Cancel BK-1042",
      "created_at": "2026-12-15T08:38:02+00:00",
      "last_active_at": "2026-12-15T08:40:11+00:00"
    },
    "messages": [
      {
        "id": "01977e3a-2b1d-7000-9000-000000000001",
        "sender": "admin",
        "text": "Cancel BK-1042",
        "sent_at": "2026-12-15T08:40:11+00:00"
      },
      {
        "id": "01977e3a-2b1d-7000-9000-000000000002",
        "sender": "advisor",
        "text": "Please confirm:\n1. Cancel reservation BK-1042 for Layla Haddad…\nReply YES to confirm or NO to cancel. This expires in 10 minutes.",
        "sent_at": "2026-12-15T08:40:11+00:00"
      }
    ],
    "has_older": false,
    "pending_confirmation": {
      "ids": ["toolu_01…"],
      "items": [{ "id": "toolu_01…", "tool": "CancelReservationTool", "summary": "Cancel reservation BK-1042 for Layla Haddad…" }],
      "expires_at": "2026-12-15T08:50:11+00:00",
      "locale": "en"
    }
  }
}
```

- `messages` is in reading order, oldest first, on every page. Put an older page above what is
  already shown. A conversation with nothing readable gives `[]`.
- `sender` is `admin` or `advisor`. Tool calls, tool results, usage and cost are never returned.
- `has_older` says whether another page exists before the first message returned.
- `pending_confirmation` has the same shape as in the chat reply, or is `null`. It belongs to the last
  message of the conversation. Answer it with the existing chat request: `decision` and
  `pending_ids`.
- The admin's own "yes", "no" or button press is not in the messages, because it is not kept.
- A `before` id from another conversation, or one that doesn't exist, is not an error. It only
  compares positions inside this conversation.
- Opening changes nothing: not `last_active_at`, the order of the list, or the waiting actions.
- It works when AI is unavailable and on a read-only account. It never calls the model.
- `404` for anything the list would not show (see Common refusals). `422` for a `before` that is not a
  UUID or a `per_page` outside 1–100.

## PATCH /api/ai-advisor/conversations/{id}

Body:

```json
{ "title": "Weekend occupancy" }
```

| Field | Rule |
| --- | --- |
| `title` | required, string, trimmed, 1–50 characters |

- `200`: `{ "message": "Advisor conversation renamed successfully.", "code": 200, "body": { …one conversation as above… } }`.
  `last_active_at` is unchanged.
- `422`: validation errors in the usual shape.

## DELETE /api/ai-advisor/conversations/{id}

- `200`: `{ "message": "Advisor conversation deleted successfully.", "code": 200, "body": null }`.
- The conversation is soft-deleted. After that it is absent from the list, and `PATCH`, `DELETE`
  and `POST /api/ai-advisor/chat` with its id return `404`. So does a chat request that was still
  waiting behind a running reply when the delete happened: its confirmed actions do not run.

## Changed: POST /api/ai-advisor/chat

- `conversation_id` must name one of the caller's **web** conversations that is not deleted, in
  the hotel the request works in. Anything else returns `404 Conversation not found.`
- **Behaviour change**: the admin's WhatsApp conversation id was accepted before and is now `404`.
- A new conversation is created with `channel = web` and a title of at most 50 characters in total. Nothing else in the request or response
  changes.
