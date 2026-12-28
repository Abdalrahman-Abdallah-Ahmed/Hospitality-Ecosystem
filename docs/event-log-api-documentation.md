# Activity Log API Documentation

> **Language (spec 053):** `message` and `errors` follow the `X-Locale` header; codes and data never change. See [localization.md](localization.md).

*Added 2026-12-25 (spec 050).* Everything that happened in a hotel, in one list: what staff did,
what the AI did and tried to do, what was offered or sent to guests, sign-ins, and what the system
did on its own. It replaces the AI activity list. The history of **one record** is still
[record history](history-api-documentation.md).

## Base URL and Headers

Same as every tenant endpoint: `X-API-KEY`, `Authorization: Bearer <token>`,
`Accept: application/json`, and `X-Hotel-Id` for an admin of several hotels. Responses use
`{ message, code, body }`.

## Who Can Call This

**Hotel admins only.** No staff role permission opens it, `history.view` included: the log shows
security events and staff IP addresses. A super admin's own token gets `403`; an admin being
impersonated may read it.

## `GET /api/event-log`

Newest first. `body` is a paginated collection (`data`, `links`, `meta`). With no filter, every
entry is listed, AI runs that changed nothing included.

| Param | Rule |
| --- | --- |
| `actor_id` | uuid: a staff member, or the person or guest the AI acted for |
| `actor_kind` | `user`, `system`, `ai_agent`, `import`; comma-separated |
| `event_type` | actions from the filters endpoint; comma-separated |
| `subject_type` | record type slug |
| `subject_id` | uuid; needs `subject_type` |
| `result` | `succeeded`, `refused`, `failed` |
| `from`, `to` | `Y-m-d`, hotel-local, inclusive; `to` not before `from` |
| `ai_category` | `data_change`, `guest_outreach`, `ai_run`; comma-separated |
| `ai_agent` | `concierge`, `admin_advisor`, `recommendation`, `insights`, `turn_signal`, `document_vision`, `guest_memory`, `knowledge`, `unattributed` |
| `ai_tool` | a tool from the filters endpoint |
| `ai_run_id` | uuid |
| `conversation_id` | string, at most 36 |
| `per_page`, `page` | default 25, max 100 |

Filters combine with AND. **AI activity only** is `actor_kind=ai_agent`.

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
  "subject": { "type": "booking", "id": "uuid", "name": "Sunset cruise", "history_url": "/api/history/booking/uuid" },
  "changes": { "status": { "from": "pending", "to": "confirmed" } },
  "changed_fields": [],
  "hidden_fields": [],
  "labels": { "event": "Booking Created", "reason": null, "fields": { "status": "Status" }, "values": { "status": { "pending": "Pending", "confirmed": "Confirmed" } } },
  "account_wide": false,
  "context": { "queue": true },
  "ai": {
    "category": "data_change", "agent": "concierge", "tool": "CreateBookingTool",
    "tool_call_id": "call-9", "run_id": "uuid", "conversation_id": "0199f3a2-…",
    "trigger_kind": null, "usage": null
  }
}
```

- `actor` is `null` for the system, a scheduled AI job and a failed sign-in. `actor.type` is
  `user` or `guest`. For an AI entry it is the person the AI acted for.
- `subject` is `null` when the entry has no record. `name` is the one the record had at the time,
  or `null` when none is known (entries older than this feature, and records whose name is text the
  AI or a guest wrote). `history_url` is `null` for types with no history page.
- `changes` is usually `{ field: { from, to } }`. Named events may hold other shapes: a plain value
  (`"task_id": "uuid"`), a list (`"stays": ["uuid"]`) or an object without `from` and `to`. Do not
  assume `from` or `to` exists. An entry for a newly created record usually has none.
- `changed_fields`: fields that changed but whose values are never recorded (`password`, a hotel
  policy's `content`).
- `hidden_fields`: fields whose recorded text is left out here (text the AI wrote, a guest's words).
  The history of that record still shows it.
- `account_wide`: a change to a setting of the whole account. It appears in every hotel of the account.
- `context` holds `ip`, `route`, `queue` and event-specific identifiers. `ip` is left out for a super
  admin, or an actor who no longer exists.
- `ai` is `null` when the AI did not act. `trigger_kind` and `usage` are set on `ai_run` entries only.
  `usage` holds requests and tokens, and when they apply `tool_choice` (the Admin AI's tool groups)
  and `guardrails` (checks that acted, names and actions only). **Cost never appears.**

### Names in the reader's language

*Added 2026-12-27 (spec 053).* Each entry has `labels`, worked out from `X-Locale` when it is read. The
stored entry never changes, so old entries are covered too.

```json
"labels": {
  "event": "عُدّل الحجز",
  "reason": null,
  "fields": { "status": "الحالة" },
  "values": { "status": { "pending": "قيد الانتظار", "confirmed": "مؤكد" } }
}
```

- `fields` names everything in `changes`, `changed_fields` and `hidden_fields`.
- `values` names only values the system defines. Text people typed is not in it: show it as it is.
- `reason` names a known reason code. It is `null` for a reason someone typed: show that as it is.
- A name nobody wrote falls back to readable English, never a blank. A new event needs its name in
  `lang/{en,ar}/labels.php`; `TranslationCompletenessTest` says which is missing.

### Usage details of a run

The `usage` below is `ai.usage` of an `ai_run` entry.

An Admin Advisor run also has `usage.tool_choice` (spec 041): the tool groups the advisor was
given for that turn, and why. Group names and a reason only, never the message.

```json
{ "usage": { "requests": 2, "input_tokens": 4100, "output_tokens": 120, "cached_tokens": 1900,
  "tool_choice": { "groups": ["core", "rooms_housekeeping"], "all": false, "reason": "classified",
                   "classifier_groups": ["rooms_housekeeping"] } } }
```

- `groups`: `core`, `reservations_stays`, `rooms_housekeeping`, `tasks_maintenance`,
  `activities_bookings`, `guests`, `knowledge`, `recommendations`, `reports_staff`. Empty when
  `all` is true.
- `all`: every tool was given.
- `reason`: `classified`, `confirmation` (the turn answered a confirmation), `image`, or every
  tool: `no_group` (a greeting, a policy question or a request the advisor refuses),
  `fallback_error`, `fallback_timeout`, `fallback_invalid`, `fallback_low_confidence`.
- `classifier_groups`: what the classifier answered, or `null` when it was not asked or failed.

A Guest Concierge or Admin Advisor run also has `usage.guardrails` (spec 042) when a guard acted
on the turn: one entry per check that acted, in the order it happened. The key is absent on a
turn no guard acted on. Check names and actions only: never the guest's or admin's message, the
reply, or the words a check matched, and never a cost.

```json
{ "usage": { "requests": 2, "input_tokens": 9120, "output_tokens": 210, "cached_tokens": 4100,
  "guardrails": [
    { "check": "injection", "side": "input", "action": "annotated" },
    { "check": "claimed_action", "side": "output", "action": "retried" }
  ] } }
```

- `check`: `injection` (the message tried to override the agent), `instruction_leak` (the reply
  repeated the agent's instructions), `internal_labels` (the reply showed an internal id or name),
  `claimed_action` (the reply said something was done that no tool did that turn),
  `unsupported_fact` (the reply gave a price or time nothing in the turn gave; Concierge only),
  `reply_language` (the reply was not in the language the person wrote in).
- `side`: `input` (before the model) or `output` (after it).
- `action`: `annotated` (the message was marked as the person's own words and the agent reminded
  that it grants nothing), `retried` (the reply was written again once and the new one passed),
  `replaced` (the person got the fixed safe reply instead; for a guest, the conversation was also
  handed to staff as an escalation), `allowed` (the check itself failed and the turn went on as it
  would without it).
- `failed`: present and `true` only when the check itself failed (an error). A failed
  `instruction_leak` check always ends in `replaced`.

### What is in it

| Entry | `event_type` |
| --- | --- |
| A record change, by staff, the AI or the system | `reservation.updated`, `user.created`, `stay.checked_in`, … |
| The AI refused or failed | `refused`, `failed` (`result` and `reason` say why) |
| Guest outreach | `pitch.offered`, `pitch.accepted`, `pitch.declined`, `pitch.no_answer`, `proactive.sent`, `proactive.skipped` |
| An agent turn or AI job | `run.completed` |
| Sign-ins | `user.signed_in`, `user.signed_out`, `user.sign_in_failed` |
| Registration | `hotel.registered` |

- One entry per changed record. A tool that changes three records has three entries, sharing
  `ai.run_id` and `ai.tool_call_id`.
- Sign-ins appear in the user's **home hotel** only. A failed attempt is recorded only for an email
  that has an account; `reason` is `password`, `two_factor` or `suspended`. Ending a support session
  is not a sign-out. A super admin's own sign-ins, and what they do from the platform
  side, are in the [platform log](superadmin-event-log-api-documentation.md) *(since 2026-12-28)*, never in a hotel's.
- Older entries: a guest's answer to a pitch made before this feature may appear twice.

## `GET /api/event-log/filters`

The choices of each filter. A plain object, not paginated.

```json
{
  "actors": [ { "id": "uuid", "name": "Maha Fathy" } ],
  "actor_kinds": ["user", "system", "ai_agent", "import"],
  "event_types": ["booking.created", "user.signed_in"],
  "subject_types": ["reservation", "booking", "user"],
  "results": ["succeeded", "refused", "failed"],
  "ai_categories": ["data_change", "guest_outreach", "ai_run"],
  "ai_agents": [ { "value": "concierge", "label": "Concierge" } ],
  "ai_tools": ["CreateBookingTool"],
  "labels": {
    "event_types": { "booking.created": "Booking Created", "user.signed_in": "User Signed In" },
    "subject_types": { "reservation": "Reservation", "booking": "Booking", "user": "User" }
  }
}
```

`actors` are staff with at least one entry, including staff since deleted; guests are not listed
(filter by a guest's id). `event_types` and `ai_tools` are those in this hotel's log. `labels` names each event and
record type in the request's language (spec 053); filter with the codes.

## Errors

| Case | Code |
| --- | --- |
| Not a hotel admin | 403 |
| No hotel | 403 `You must belong to a hotel.` |
| A value the filters endpoint does not offer, or a bad format | 422, keyed by the parameter |
| A person, record, run or conversation of another hotel | 200, empty list |
| Any write method | 405 |

## Removed: `GET /api/ai-activity`

| Old parameter | New |
| --- | --- |
| `category`, `agent`, `tool` | `ai_category`, `ai_agent`, `ai_tool` |
| `acted_for_type`, `acted_for_id` | `actor_id` with `actor_kind=ai_agent` |
| `target_type` | `subject_type` |
| `ai_run_id`, `conversation_id`, `result`, `from`, `to` | unchanged |

`changes_count` has no replacement: each changed record is its own entry. The old list is
`actor_kind=ai_agent`.
