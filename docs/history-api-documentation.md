# Record History (Audit Trail) API Documentation

> **Language (spec 053):** `message` and `errors` follow the `X-Locale` header; codes and data never change. See [localization.md](localization.md).

Every create, update, and delete of an audited record is written to an
append-only `event_log`. The whole hotel's log is read by admins at [`/api/event-log`](event-log-api-documentation.md)
*(since 2026-12-25)*. This endpoint reads the history of one record — who
changed it, when, and from what.

> **Super admins (spec 028, 2026-11-10):** a super admin's own token gets `403` `Super admins use /api/superadmin.` on every endpoint in this document, before any record is looked up. A super admin reaches a hotel only through an [impersonation session](superadmin-impersonation-api-documentation.md), which acts as the hotel user with that user's permissions.

## Base URL

`GET /api/history/{type}/{id}`

`{type}` is one of: `reservation`, `sale`, `stay`, `guest`,
`recommendation`, `task`, `ai-insights`, `activity`, `knowledge-base-article`,
`booking`, `room`, `room-type`, `guest-memory`.
Any other value returns `404`. (`activity` and `knowledge-base-article` were
added on 2026-10-09, when both became audited records — SPEC-055. `booking`,
`room`, `room-type` and `guest-memory` were added on 2026-10-10 so every record
an AI can change has a readable history — SPEC-083. A guest memory is deleted
for good, but its history stays readable; it never contains the memory's
text.) A global
knowledge base article belongs to no hotel, so it is not reachable here by a
hotel user (`404`).

## Required Headers

```http
X-API-KEY: {your_api_key}
Authorization: Bearer {login_token}
Accept: application/json
```

## Who Can Call This

`App\Policies\EventLogPolicy`: the caller's `role` must be `admin`, or an employee whose [staff role](/D:/Hospitality%20Ecosystem/docs/staff-roles-api-documentation.md)
grants `history.view`. The events returned are automatically scoped to the caller's own
hotel(s) — asking for a record that belongs to another hotel returns `404`, the
same as an id that doesn't exist. A soft-deleted record still has a readable
history (that is the point of the log).

## Query Parameters

| Param | Default | Notes |
| --- | --- | --- |
| `per_page` | 15 | Page size. |
| `page` | 1 | 1-indexed. |

Results are ordered newest first (`occurred_at` descending).

## The Event Object

```json
{
  "id": "01a0f2c1-...",
  "hotel_id": "01a00c93-...",
  "event_type": "reservation.updated",
  "subject_type": "App\\Models\\Reservation",
  "subject_id": "01a01133-...",
  "actor_type": "App\\Models\\User",
  "actor_id": "01a00abc-...",
  "actor_kind": "user",
  "changes": {
    "reservation_value": { "from": "100.00", "to": "250.00" },
    "status": { "from": "pending", "to": "confirmed" }
  },
  "context": { "ip": "203.0.113.4", "route": "api/reservation/01a01133-..." },
  "evidence_level": "L1",
  "reason": null,
  "labels": {
    "event": "Reservation Updated",
    "reason": null,
    "fields": { "reservation_value": "Reservation Value", "status": "Status" },
    "values": { "status": { "pending": "Pending", "confirmed": "Confirmed" } }
  },
  "occurred_at": "2026-09-02T09:14:22.000000Z",
  "actor": { "id": "01a00abc-...", "name": "Maha Fathy", "...": "..." }
}
```

Field notes:

- `labels` *(since 2026-12-27)* names the event, its fields and the values the system defines, in the
  request's language: see [the activity log](event-log-api-documentation.md#names-in-the-readers-language).
- `event_type` is `{record}.{verb}`. Verbs are `created`, `updated`, `deleted`,
  plus named ones: `sale.voided`, and stay lifecycle
  (`stay.checked_in`, `stay.checked_out`, `stay.no_show`, `stay.cancelled`,
  `stay.expected`). Bulk imports collapse to a single
  `hotel.sales_imported` / `hotel.reservations_imported` event with the
  import summary in `changes` — the individual rows are **not** logged one by
  one. An import of rooms or activities (`hotel.rooms_imported`,
  `hotel.activities_imported`) has that event too, and each record it added or
  changed keeps its own entry (spec 055).
- `actor_kind` is one of `user` (a human, `actor` is populated), `system` (a
  scheduled/internal process), `ai_agent` (written by an LLM agent or its
  tools), `import`. For `ai_agent`, `actor` is the person the AI acted for: the
  staff user for the Admin AI, the **guest** for the WhatsApp Concierge
  (*since 2026-10-10*), or null for a scheduled job.
- `changes` is `{ field: { from, to } }` for updates, `{ field: { to } }` for
  creates, and absent for deletes. Only an allow-listed set of business columns
  per record type appears here — derived fields (hashes) and secrets never do.
  Enum and date values are normalised to strings.
- `context` carries the request ip and route when the change came from an HTTP
  request; `{ "queue": true }` when it came from a queued job. An AI write adds
  `context.ai = { agent, tool, tool_call_id, conversation_id, run_id }`
  (`run_id` *since 2026-10-10*): the same run id as the
  entries of that turn in the [activity log](event-log-api-documentation.md).
- Access events (*since 2026-10-10*): `guest.conversation_viewed` (with
  `context.conversation_id`) and `guest.memories_viewed` record who read a
  guest's conversation or memories. `hotel.guest_memories_toggled` records the
  hotel switch.
- `evidence_level` on the event itself is `L1` — a record change is a directly
  observed fact. (This is separate from the `evidence_level` on the AI
  insight/recommendation *content*.)
- `reason` is set for events that carry one (e.g. a voided sale).

## Super Admin Actors

When an event's actor is a super admin, or a user who no longer exists:

- `actor` has only `id` and `name`, or is `null` if the user no longer exists.
- `context` has no `ip`.

The stored row doesn't change. A super admin's own token gets `403` on this route (spec 028).

A write made through an [impersonation session](superadmin-impersonation-api-documentation.md) names the super admin as actor, with the user in `context.impersonated_user_id`.

## Example

```bash
curl "https://your-domain.com/api/history/sale/01a01133-2cfc-717b-bbb3-a61663b8b201?per_page=50" \
  -H "Accept: application/json" \
  -H "X-API-KEY: YOUR_API_KEY" \
  -H "Authorization: Bearer USER_LOGIN_TOKEN"
```

`body` is a Laravel paginator; read rows from `body.data`.

## Related Docs

- `docs/sales-api-documentation.md` — the sales whose voids show up here.
- `docs/ai-insights-api-documentation.md` / `docs/reservation-recommendations-api-documentation.md` — the `evidence_level` on AI content.
