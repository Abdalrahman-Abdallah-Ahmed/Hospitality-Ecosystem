# Contract: Activity Log Screen

For the frontend repository. Data comes from [event-log-api.md](event-log-api.md).

## Screen

- Path `/activity-log`, menu item "Activity log", hotel admins only (role, not `history.view`).
- Opens with no filter: every entry, AI runs included.
- Always shown: person, record type, action, result, from, to, and an **AI activity only** switch.
- The switch sends `actor_kind=ai_agent`. When on, it also shows kind of activity (all, changes, guest outreach, runs), agent and tool. Turning it off clears those three, the run and the conversation.
- Choices come from `GET /api/event-log/filters`, not from lists in the frontend.
- All filters live in the URL, so a filtered view can be linked and survives a refresh.
- Each entry's details offer **Filter by this record** (`subject_type` and `subject_id`) and **Filter by this person** (`actor_id`, which is the guest when the AI acted for one). The chosen filter is shown by name as a removable chip.
- Opening an entry shows its field changes, in any shape the API allows, `changed_fields` and `hidden_fields` by name, and for AI entries the run's usage, guardrails, trigger and links to filter by that run or conversation.
- "All history of this record" keeps using the history panel when `history_url` is set.

## What happens to the AI activity screen

| Today | After |
| --- | --- |
| `/ai-activity` page | Removed. Redirects to `/activity-log` with the AI switch on, keeping `conversation` and `run` |
| "AI Activity" menu item | Removed; "Activity log" takes its place |
| "What the AI did" link on a conversation | `/activity-log` with the AI switch on and that conversation; admins only |
| Kind tabs, agent, result, dates | Filters on the new screen |
| "Turn" and "Conversation" filters in an entry | Kept |
| "Records changed" count | Removed: each changed record is its own entry |
| `aiActivity` service, store and types | Removed once unused; display helpers that still apply move to the new screen |
| `e2e/superadmin-hotel-lockout.spec.ts` | Uses the new path and endpoint |

An employee with `history.view` loses the menu item and the conversation link. The redirect takes them to a page that says they have no access. The history panel still works for them.
