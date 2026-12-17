# Latest changes — 2026-12-15

## AI Advisor: chat history (spec 043)

The dashboard can now show an admin's past advisor chats, open one to read it, pick it up again, rename it, or delete it. Details: [ai-advisor-chat-api-documentation.md](ai-advisor-chat-api-documentation.md#conversation-history).

### New: four routes

| Route | Does |
| --- | --- |
| `GET /api/ai-advisor/conversations` | The admin's chats, newest activity first. `?page=&per_page=` (1–100, default 20). Each entry: `id`, `title`, `created_at`, `last_active_at`. |
| `GET /api/ai-advisor/conversations/{id}` | **Open a chat.** `?before=<message id>&per_page=` (1–100, default 50). Returns `{ conversation, messages, has_older, pending_confirmation }`: the latest messages oldest first, and any action still waiting for confirmation. See below. |
| `PATCH /api/ai-advisor/conversations/{id}` | Rename. Body `{ "title": "…" }`, 1–50 characters after trimming. Returns the chat in the list's shape. |
| `DELETE /api/ai-advisor/conversations/{id}` | Delete (soft: the chat is kept on record but never shown or continued again). `body` is `null`. |

Admins only, in the hotel the request works in (`X-Hotel-Id`). An employee gets `403`. Rename and delete get `402` on a read-only account; listing and opening always work. None of them spends AI credits.

### How the history panel works

1. Call the list when the Advisor screen opens.
2. When the admin picks a chat, open it with `GET /api/ai-advisor/conversations/{id}` and show its `messages`. Their next message goes to `POST /api/ai-advisor/chat` with that `id` as `conversation_id`. The advisor continues with the earlier context, and the chat moves to the top of the list.
3. Older messages: when `has_older` is true, call the open route again with `before` set to the `id` of the first message you hold, and put the result above it. Never use page numbers.
4. A new chat gets its `conversation_id` with its first reply. Refresh the list after it.
5. Treat `404` on any of the three routes as "already gone": refresh the list.

### Opening a chat: what to show

- Messages are `{ id, sender: "admin" | "advisor", text, sent_at }`. Render `text` as markdown, like a live reply. Nothing about tools or cost is returned.
- **Waiting actions come back.** If `pending_confirmation` is not `null`, show the Confirm / Cancel card under the last message, with a countdown to `expires_at`, and answer it as you do for a live reply: `POST /api/ai-advisor/chat` with `conversation_id`, `decision` and `pending_ids`. It is `null` after 10 minutes, once another message dropped it, or once it was answered. A message that is exactly a confirm word (`yes`, `ok`, `نعم`) still confirms it, so show the card before the admin types.
- The question the advisor asked stays in `messages` after it is answered or has expired.
- **Not in the messages:** the admin's own "yes", "no" or button press (it is not kept), and a message whose turn failed. Questions asked before this backend change are not shown unless their actions are still waiting.
- Opening a chat doesn't move it in the list. Only a new message does.
- `422` for a `before` that isn't a UUID or a `per_page` outside 1–100.

### Changed: the chat refuses some `conversation_id`s

`POST /api/ai-advisor/chat` answers `404 "Conversation not found."` for a `conversation_id` that is:

- the admin's own **WhatsApp** conversation (before, it was accepted; it is kept apart on purpose so a "yes" on one screen never confirms actions shown on the other, and it is not in the list),
- a chat the admin **deleted**, or
- in another hotel than the one the request works in (as before).

A chat that was already open when it was deleted gets this `404` on its next message.

### Titles

An automatic title is now at most 50 characters in total, including the `...` that marks a shortened one. Before, it could reach 53.
