# Contract: Event Log API

Tenant routes with the usual stack (`X-API-KEY`, bearer token, `X-Hotel-Id`). Responses are `{ message, code, body }`.

**Access**: hotel admins only. An employee gets `403` whatever their role grants. A super admin's own token gets `403`; an impersonated admin may read.

## `GET /api/event-log`

Newest first. `body` is a paginated collection (`data`, `links`, `meta`).

| Param | Rule |
| --- | --- |
| `actor_id` | uuid: a person, or the person or guest the AI acted for |
| `actor_kind` | `user`, `system`, `ai_agent`, `import`; comma-separated |
| `event_type` | actions from the filters endpoint; comma-separated |
| `subject_type` | record type slug |
| `subject_id` | uuid; requires `subject_type` |
| `result` | `succeeded`, `refused`, `failed` |
| `from`, `to` | `Y-m-d`, hotel-local, inclusive; `to` not before `from` |
| `ai_category` | `data_change`, `guest_outreach`, `ai_run`; comma-separated |
| `ai_agent` | `AiAgentName` value |
| `ai_tool` | a tool from the filters endpoint |
| `ai_run_id` | uuid |
| `conversation_id` | string, max 36 |
| `per_page`, `page` | default 25, max 100 |

`actor_kind=ai_agent` alone is the "AI activity only" filter: every AI entry has that kind, whatever its category, and no other entry does.

All filters combine with AND. No filter means every entry, AI runs included.

```json
{
  "id": "uuid",
  "occurred_at": "2026-12-25T18:40:03+00:00",
  "event_type": "booking.created",
  "result": "succeeded",
  "reason": null,
  "actor_kind": "ai_agent",
  "actor": { "type": "guest", "id": "uuid", "name": "Sara Khan" },
  "impersonated_user_id": null,
  "subject": {
    "type": "booking", "id": "uuid", "name": "Sunset cruise",
    "history_url": "/api/history/booking/uuid"
  },
  "changes": { "status": { "to": "confirmed" } },
  "changed_fields": [],
  "hidden_fields": [],
  "account_wide": false,
  "context": { "queue": true },
  "ai": {
    "category": "data_change", "agent": "concierge", "tool": "CreateBookingTool",
    "tool_call_id": "call-9", "run_id": "uuid", "conversation_id": "0199f3a2-…",
    "trigger_kind": null, "usage": null
  }
}
```

- `actor` is `null` for the system, a scheduled AI job and a failed sign-in. `actor.type` is `user` or `guest`.
- `subject` is `null` when the entry has no record. `name` is `null` when none is known. `history_url` is `null` for types with no history page.
- `changes` is usually `{ field: { from, to } }`, or `{ field: { to } }` on create. Named events may hold other shapes: a plain value (`"task_id": "uuid"`), a list (`"stays": ["uuid"]`) or an object without `from` and `to`. The client must show any of them, and must not assume `from` or `to` exists.
- `changed_fields`: fields that changed but whose values are never recorded, such as `password`.
- `hidden_fields`: fields whose recorded text is not shown here (AI-written text, guests' words).
- `context` has only `ip`, `route`, `queue` and event-specific identifiers. `ip` is left out for a super admin, or an actor who no longer exists.
- `ai` is `null` when the AI did not act. `trigger_kind` and `usage` are set on `ai_run` entries only. Cost never appears.

## `GET /api/event-log/filters`

```json
{
  "actors": [ { "id": "uuid", "name": "Maha Fathy" } ],
  "actor_kinds": ["user", "system", "ai_agent", "import"],
  "event_types": ["booking.created", "user.signed_in"],
  "subject_types": ["booking", "reservation", "user"],
  "results": ["succeeded", "refused", "failed"],
  "ai_categories": ["data_change", "guest_outreach", "ai_run"],
  "ai_agents": [ { "value": "concierge", "label": "Concierge" } ],
  "ai_tools": ["CreateBookingTool"]
}
```

`actors` are staff with at least one entry, including staff since deleted. Guests are not listed; filter by a guest's id. `event_types` and `ai_tools` are those present in this hotel's log. The body is not a model, so it is a plain array.

## Errors

| Case | Code |
| --- | --- |
| Not a hotel admin | 403 |
| No hotel | 403 `You must belong to a hotel.` |
| A value the filters endpoint does not offer, or a bad format | 422, keyed by the parameter |
| Person, record, run or conversation of another hotel | 200, empty list |
| Any write method | 405 |

## Changed: `GET /api/history/{type}/{id}`

Same path, access (`history.view`) and shape. A recommendation's history now also shows its guest outreach entries. `subject_type` accepts no new values.

## Removed: `GET /api/ai-activity`

`404` after release. How its parameters map:

| Old | New |
| --- | --- |
| `category`, `agent`, `tool` | `ai_category`, `ai_agent`, `ai_tool` |
| `acted_for_type`, `acted_for_id` | `actor_id` with `actor_kind=ai_agent` |
| `target_type` | `subject_type` |
| `ai_run_id`, `conversation_id`, `result`, `from`, `to` | unchanged |

`changes_count` has no replacement: each changed record is its own entry. For the old list, send `actor_kind=ai_agent`.
