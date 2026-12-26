# Stays, Check-in and Check-out API Documentation

> **Language (spec 053):** `message` and `errors` follow the `X-Locale` header; codes and data never change. See [localization.md](localization.md).

**Feature**: Stay Lifecycle and Check-in/out (SPEC-023, SPEC-024, SPEC-025, Phase 4)

**Date**: 2026-09-24

---

> **Super admins (spec 028, 2026-11-10):** a super admin's own token gets `403` `Super admins use /api/superadmin.` on every endpoint in this document, before any record is looked up. A super admin reaches a hotel only through an [impersonation session](superadmin-impersonation-api-documentation.md), which acts as the hotel user with that user's permissions.

## Overview

A **stay** is a guest being physically in one room. Every room line of a reservation has
exactly one stay, so a reservation for 2 Deluxe rooms has 2 stays.

| Stay status | Meaning |
| --- | --- |
| `expected` | Booked, not arrived yet |
| `in_house` | Checked in, in the room now |
| `departed` | Checked out |
| `cancelled` | The room line or the reservation was cancelled before arrival |
| `no_show` | Reserved for a later release (SPEC-012) |

Stays are created and kept in step with the reservation automatically. Guests are checked
in and out with the endpoints below, which also move the room and reservation statuses:

- **Check-in**: stay → `in_house`, room → `occupied`, reservation → `checked_in` as soon as
  its **first** room checks in.
- **Check-out**: stay → `departed` (with the nights actually stayed), room → `available`
  and housekeeping `dirty`, one **cleaning task** for the room, reservation →
  `checked_out` once its **last** room is out.

Every check-in and check-out is audited (`stay.checked_in` / `stay.checked_out`), and so
are the room and reservation status changes they cause.

Nothing here adds a sale.

All endpoints need the `X-API-KEY` header and a Bearer token. Responses use the usual
`{ "message", "code", "body" }` shape.

---

## The stay object

```json
{
  "id": "uuid",
  "hotel_id": "uuid",
  "guest_id": "uuid",
  "reservation_id": "uuid",
  "reservation_room_id": "uuid",
  "room_id": "uuid or null",
  "planned_arrival_date": "2026-10-01",
  "planned_departure_date": "2026-10-04",
  "checked_in_at": "2026-10-01T14:05:00+00:00",
  "checked_out_at": null,
  "status": "in_house",
  "adults": 2,
  "children": 1,
  "nights": null,
  "room_revenue": "150.00",
  "currency": "USD",
  "room_type": { "id": "uuid", "name": "Deluxe" },
  "guest": { "...": "GuestResource" },
  "reservation": { "...": "ReservationResource" },
  "room": { "...": "RoomResource, or null while no room is assigned" }
}
```

- `adults` / `children`: the reservation's party is kept on the first room's stay; other
  stays show 0. The reservation holds the real totals.
- `room_revenue`: the reservation value split evenly across its rooms.
- On the front-desk lists only: `is_late`, `is_past_departure`, `is_overdue` (see below).

---

## Front-desk lists

**Authorization**: `stays.view` (not an employee default).


### `GET /api/stays/arrivals?date=YYYY-MM-DD`

Stays still `expected` whose arrival is the day or earlier, on live room lines of
`pending`, `confirmed` or `checked_in` reservations.

- `is_late`: the arrival date is before the day.
- `is_past_departure`: the departure date has also passed. The stay cannot be checked in
  until the reservation's dates are corrected or the room is cancelled.
- Pending reservations are listed so the desk sees them, but must be confirmed before
  check-in.

### `GET /api/stays/departures?date=YYYY-MM-DD`

Stays `in_house` whose departure is the day or earlier. `is_overdue`: the departure date
is before the day.

### `GET /api/stays/in-house`

Every stay `in_house`, with `is_overdue`.

`date` defaults to today in the hotel's timezone. Each list is sorted by room number
(unassigned rooms last), then guest name, and is not paginated.

```json
{
  "message": "Stays fetched successfully.",
  "code": 200,
  "body": { "date": "2026-10-01", "stays": [ "stay objects" ] }
}
```

`422` for a malformed `date`.

### `GET /api/stays`

The generic index: `filter[status]`, `filter[room_id]`, `filter[guest_id]`,
`filter[reservation_id]`, `filter[planned_arrival_date]`,
`filter[planned_departure_date]`, `search` (guest name or phone, reservation code),
`sort`, `page`, `per_page`.

### `GET /api/stays/{stay}`

One stay. Another hotel's stay returns `403`.

---

## Check-in

**Authorization**: `stays.check_in` (not an employee default).

### `POST /api/stays/{stay}/check-in` — one room

```json
{
  "room_id": "uuid (optional)",
  "checked_in_at": "2026-10-01T13:00:00+03:00 (optional)"
}
```

### `POST /api/reservation/{reservation}/check-in` — every room waiting

```json
{
  "rooms": [ { "stay_id": "uuid", "room_id": "uuid" } ],
  "checked_in_at": "optional"
}
```

A whole-reservation check-in checks in **every** room still waiting, or **none**: if one
room fails a rule, nothing is saved and every failing room is listed. Rooms already in the
house are left as they are.

### Rules

A room can be checked in when all of these hold:

| Rule | Error key | Message |
| --- | --- | --- |
| The reservation is `confirmed` (or already `checked_in`) | `stays.{id}.reservation_status` | "Reservation is pending; only confirmed reservations can be checked in." |
| The room line is not cancelled and the stay is `expected` | `stays.{id}.stay_status` | "This room is cancelled." |
| Today (hotel time) is on or after the arrival date… | `stays.{id}.dates` | "Arrival is 2026-10-02." |
| …and before the departure date | `stays.{id}.dates` | "The departure date has passed; correct the reservation dates first." |
| A room is assigned, or named in the request | `stays.{id}.room` | "Assign or name a room first." |
| The room is not out of order (`out_of_order` status) | `stays.{id}.room` | "Room 204 is out of order." |
| No other guest is in the room | `stays.{id}.room` | "Room 204 is occupied." |

**Naming a room.** For a line with no room assigned, `room_id` (or `rooms[]`) puts the
guest in that room and checks them in as one action. The room must belong to the hotel,
be of the line's room type, and not be booked by another reservation on any of the same
nights. Otherwise the error is under `stays.{id}.room_id`, e.g. "Room 204 is not of the
line's room type." or "The selected room is not available." (also for another hotel's
room). A room cannot be swapped on a line that already has one: "This line already has
room 203; reassign it first."

**A room that is not ready** (not clean, or not yet inspected when the hotel requires inspection) is still checked in, with a warning.

**An earlier time.** `checked_in_at` records a check-in entered late. It must be earlier
today (hotel time), not in the future; otherwise `422` on `checked_in_at`. The audit row
keeps both the given time and `entered_at`.

**Repeats** change nothing and return `200` with the current state. Two desks checking in
the same room at the same moment get one check-in.

### Response

```json
{
  "message": "Checked in.",
  "code": 200,
  "body": {
    "reservation": { "...": "ReservationResource", "status": "checked_in" },
    "stays": [ "stay objects" ],
    "warnings": [ { "stay_id": "uuid", "message": "Room 204 is not ready (dirty)." } ]
  }
}
```

Failure (`422`, nothing saved):

```json
{
  "message": "2 rooms cannot be checked in.",
  "code": 422,
  "errors": {
    "stays.<uuid-1>.room": ["Assign or name a room first."],
    "stays.<uuid-2>.room": ["Room 205 is occupied."]
  }
}
```

---

## Check-out

**Authorization**: `stays.check_out` (not an employee default).

### `POST /api/stays/{stay}/check-out` — one room

### `POST /api/reservation/{reservation}/check-out` — every room in the house

```json
{ "checked_out_at": "optional: earlier today, not before the check-in" }
```

For each room:

- The stay becomes `departed`, with `nights` counted by calendar date from check-in to
  check-out (hotel time). A guest who leaves early frees the rest of their nights for
  sale right away.
- The room becomes `available` (an `out_of_order` room stays `out_of_order`) and its
  housekeeping status `dirty`.
- One cleaning task (`cleaning_reason: check_out`): `created_by: system`,
  `status: pending`, `priority: normal`, title "Clean room 204 after check-out", linked to
  the room, reservation, guest and stay, assigned to the hotel's **housekeeping team** and
  filed under its **cleaning category** (hotel settings, see below). If the room already
  has an open stay-over cleaning task, that task is returned instead and becomes the
  check-out clean. The Housekeeping team is emailed (see
  [task-management-api-documentation.md](task-management-api-documentation.md#45-notifications)).

The reservation becomes `checked_out` when none of its rooms is in the house any more.

**Rooms that never arrived.** The last room of a reservation cannot be checked out while
another of its rooms is still `expected`: `422` on `stays.expected`, "Cancel the rooms
that did not arrive first: RES-1001 Deluxe (unassigned)." Mark that room a no-show
(`POST /api/stays/{id}/no-show`, below), or remove it from the reservation, then check
out. A no-show room never blocks the check-out.

**Activity bookings (2026-12-21).** When the last room leaves before the planned departure,
the reservation's activity bookings that start after today are cancelled and prepaid ones
kept. A no-show of the last waiting room cancels them too. Both answers list them in
`activity_bookings`, and they can be previewed: see
[reservations-api-documentation.md](reservations-api-documentation.md#activity-bookings-of-a-reservation-2026-12-21).

---

## Room move (2026-10-30)

> **Added 2026-10-30 (SPEC-021, `specs/020-room-assignment`).** Before this, an in-house
> guest's room could be changed through `PUT /api/reservation/{id}`; that now answers
> `422` and points here.

### `POST /api/stays/{stay}/move-room` — move a guest in the house

Permission: `reservations.move_room` (not a default; `overbook_override: true` also needs
`reservations.overbook`).

```json
{ "room_id": "<room 210>", "reason": "Air conditioning failed in 204", "upgrade": false }
```

| Field | Rule |
| --- | --- |
| `room_id` | required uuid, a room of this hotel |
| `reason` | required, 1–500 characters; stored on the audit entry |
| `upgrade` | optional boolean; `true` to move into a room of another type (see [upgrades](reservations-api-documentation.md#8-room-assignment-2026-10-30)) |
| `overbook_override` | optional boolean |

The stay and its line move to the new room together; the check-in time and the
reservation's dates are unchanged. The new room becomes `occupied`; the old one is freed
and marked housekeeping `dirty` with a cleaning task, as on check-out. The move is audited
as `stay.room_moved` (`from_room`, `to_room`, `reason`). **Nothing is sent to the guest**;
staff tell them.

Response `200`:

```json
{
  "stay": "<stay object, room = the new room>",
  "vacated_room": { "id": "…", "room_number": "204", "housekeeping_status": "dirty" },
  "cleaning_task_id": "…",
  "open_room_change_requests": ["<task objects>"],
  "warnings": []
}
```

`open_room_change_requests` lists the guest's open room-change requests for this stay
(made through the Concierge). They are not closed automatically: complete them when the
guest has been told.

Errors (`422`):

| Field | Message |
| --- | --- |
| `stay` | "Only a guest in the house can be moved to another room." |
| `reason` | missing or longer than 500 characters |
| `room_id` | "The selected room is not available." (missing or another hotel's) |
| `room_id` | "The guest is already in room 204." |
| `room_id` | "Room 210 is out of order." / "Room 210 is occupied." |
| `room_id` | "Room 210 is booked for RES-0042 on overlapping nights." (any night of the stay) |
| `room_id` | "Room 501 is not of the line's room type; send upgrade to place it anyway." |

Another hotel's stay → `404`.

## No-show (2026-10-21)

### `POST /api/stays/{stay}/no-show` — one room never arrived

### `POST /api/stays/{stay}/undo-no-show` — that room waits again

Needs `reservations.no_show`. Optional body `{ "reason": "..." }`.

- Marking needs an `expected` room, the arrival day reached (hotel time), and a `pending`,
  `confirmed` or `checked_in` reservation. The stay becomes `no_show`, its room is
  released, and it leaves the arrivals list. When it was the last room waiting, the
  reservation becomes `no_show`.
- Undo works only while the reservation is not checked out ("This reservation is checked
  out; its no-show rooms are final.") or cancelled, and only for a room whose line wasn't
  cancelled. Availability is re-checked (`overbook_override`, as on the reservation). A
  room given to another booking meanwhile is taken off this line, with a message in
  `warnings`; the restored stay follows the reservation's current dates.
- Errors are `422` on `stays`, like check-in.

The whole-reservation forms are in
[reservations-api-documentation.md](reservations-api-documentation.md#no-shows-2026-10-21).

**Errors**: a stay that is `expected` or `cancelled` → `422` on `stays.{id}.stay_status`;
a bad `checked_out_at` → `422` on `checked_out_at`.

**Repeats** of a departed stay change nothing: no second cleaning task, no second audit
row.

```json
{
  "message": "Checked out.",
  "code": 200,
  "body": {
    "reservation": { "...": "ReservationResource", "status": "checked_out" },
    "stays": [ "stay objects" ],
    "cleaning_tasks": [ { "...": "TaskResource" } ],
    "activity_bookings": { "cancelled": [], "kept_prepaid": [], "needs_attention": [] }
  }
}
```

---

## Housekeeping defaults (hotel settings)

Every hotel has a Housekeeping team and Cleaning category, set as its
`housekeeping_team_id` and `cleaning_task_category_id`. `PUT /api/hotel/{hotel}` (admins)
can change them: the team must be one of the hotel's active teams, and the category must
belong to that team. They are chosen by id, so the team can be named in any language. See
[hotel-api-documentation.md](hotel-api-documentation.md).

---

## Admin AI

The Admin Advisor has three new tools, with the same rules and messages as the endpoints
and the same permissions for the admin it acts for. Its writes are audited with
`actor_kind: ai_agent`.

| Tool | What it does |
| --- | --- |
| Stays list | Arrivals, departures or in-house for a day |
| Check-in | Every waiting room of a reservation, or only named room numbers; can put a guest in a named room for an unassigned line |
| Check-out | Every room in the house, or only named room numbers |
| No-show | Mark or undo a no-show for a whole reservation or one room number; marking asks the admin to confirm first (`reservations.no_show`) |

The Guest Concierge cannot check guests in or out or mark no-shows, and tells guests to
contact the front desk.

---

## Permissions

| Permission | Endpoints |
| --- | --- |
| `stays.view` | `GET /api/stays`, `GET /api/stays/{id}`, `GET /api/stays/arrivals`, `GET /api/stays/departures`, `GET /api/stays/in-house` |
| `stays.check_in` | `POST /api/stays/{id}/check-in`, `POST /api/reservation/{id}/check-in`, and `status: checked_in` on the reservation edit |
| `stays.check_out` | `POST /api/stays/{id}/check-out`, `POST /api/reservation/{id}/check-out`, and `status: checked_out` on the reservation edit |
| `reservations.no_show` | `POST /api/stays/{id}/no-show`, `POST /api/stays/{id}/undo-no-show`, `POST /api/reservation/{id}/no-show`, `POST /api/reservation/{id}/undo-no-show` |

None of them is an employee default: grant them to front-desk roles.
