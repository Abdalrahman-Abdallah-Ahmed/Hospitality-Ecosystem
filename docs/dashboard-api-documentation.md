# Dashboard API Documentation

> **Language (spec 053):** `message` and `errors` follow the `X-Locale` header; codes and data never change. See [localization.md](localization.md).

This document describes the dashboard summary endpoint, defined by `App\Http\Controllers\Core\DashboardController`.

The caller needs the `dashboard.view` permission and must belong to a hotel; otherwise the
answer is `403`.

**Caching (spec 017, FR-023):** the response is reused for 60 seconds per set of
hotels the caller can see, per server day and per `date`. Calls within that window return
the same figures; a caller who can see a different set of hotels (a group admin, a super
admin, a single-hotel employee), or a call for another `date`, is computed separately. The permission check runs on every call, before the cache
is read. `received_today` is not part of the cache.

> **Super admins (spec 028, 2026-11-10):** a super admin's own token gets `403` `Super admins use /api/superadmin.` on every endpoint in this document, before any record is looked up. A super admin reaches a hotel only through an [impersonation session](superadmin-impersonation-api-documentation.md), which acts as the hotel user with that user's permissions.

## Base URL

`GET /api/dashboard`

## Required Headers

Every request needs all three:

```http
X-API-KEY: {your_api_key}
Authorization: Bearer {login_token}
Accept: application/json
```

- `X-API-KEY` is checked by the `api.key` middleware.
- `Authorization: Bearer {login_token}` is required — the route is inside `auth:sanctum`.
- Without a valid bearer token, the API returns HTTP `401 Unauthenticated.` before any controller logic runs.

## Who Can Call This

Any authenticated user holding `dashboard.view` (admins, employees without a [staff role](/D:/Hospitality%20Ecosystem/docs/staff-roles-api-documentation.md), and employees whose role grants it), **as long as they belong to a hotel.** An employee whose role leaves out `dashboard.view` gets `403` `{ "message": "This action is unauthorized.", "code": 403, "body": null }`. A user with no `hotel_id` gets a `403` — see below. A super admin's own token gets `403` `Super admins use /api/superadmin.` (spec 028); the platform-wide figures are in the [super admin dashboard](superadmin-dashboard-api-documentation.md). There is no hotel-scoping query param; the response is always scoped to the caller's own hotel. (There is an optional `?date=` param — see [Occupancy Object](#occupancy-object) — but it only changes which date the occupancy figures describe, not which hotel.)

## Response Format

```json
{
  "message": "Some message",
  "code": 200,
  "body": {}
}
```

## Success Response

HTTP `200 OK`:

```json
{
  "message": "Dashboard data fetched successfully.",
  "code": 200,
  "body": {
    "pending_tasks": 4,
    "in_progress_tasks": 2,
    "today_arrivals_count": 3,
    "today_arrivals": [
      {
        "id": "019fc000-3333-7000-9000-abcdef123456",
        "hotel_id": "019f9b37-c265-726d-a6fe-f7eaa7852636",
        "guest_id": "019fabcd-1234-7000-9000-123456789abc",
        "reservation_id": "RES-1001",
        "arrival_date": "2026-08-08",
        "departure_date": "2026-08-11",
        "status": "confirmed",
        "...": "the other reservation fields, as in the Reservations API doc",
        "rooms": [
          {
            "id": "019fc000-4444-7000-9000-000000000001",
            "room_type_id": "019f9b37-c267-7000-a000-00000000dlx1",
            "room_id": "019f9b37-c268-738c-bc46-53281c1763cf",
            "status": "reserved",
            "room_type": { "id": "019f9b37-c267-7000-a000-00000000dlx1", "name": "Deluxe", "...": "..." },
            "room": { "id": "019f9b37-c268-738c-bc46-53281c1763cf", "room_number": "101", "floor": "1", "status": "occupied", "...": "..." }
          }
        ],
        "room_summary": [
          { "room_type_id": "019f9b37-c267-7000-a000-00000000dlx1", "room_type_name": "Deluxe", "quantity": 1 }
        ]
      }
    ],
    "today_departures_count": 1,
    "today_departures": [
      { "...": "same shape as today_arrivals, filtered by departure_date instead" }
    ],
    "vip_guests_count": 1,
    "vip_guests": [
      {
        "id": "019fabcd-1234-7000-9000-123456789abc",
        "first_name": "Sara",
        "last_name": "Ahmed",
        "preferred_language": "en",
        "stays": [
          {
            "id": "019fabcd-5555-7000-9000-abcdef123456",
            "status": "in_house",
            "room_id": "019f9b37-c268-738c-bc46-53281c1763cf",
            "...": "the full stay object, as on the guest object in the Guest API doc",
            "room": {
              "id": "019f9b37-c268-738c-bc46-53281c1763cf",
              "room_number": "101",
              "...": "..."
            }
          }
        ]
      }
    ],
    "occupancy": {
      "date": "2026-08-26",
      "occupied_rooms": 5,
      "total_rooms": 8,
      "percentage": 62.5,
      "basis": "room_status_snapshot",
      "as_of": "2026-08-26T14:03:11+00:00",
      "historical_supported": true
    },
    "booking_value_today": [{ "currency": "EGP", "amount": "5000.00" }, { "currency": "USD", "amount": "100.00" }],
    "received_today": [{ "currency": "EGP", "amount": "450.00" }]
  }
}
```

### Field notes for the UI

| Field | Meaning |
| --- | --- |
| `pending_tasks` | Count of the caller's hotel's tasks with `status: pending`. |
| `in_progress_tasks` | Count of the caller's hotel's tasks with `status: in_progress`. |
| `today_arrivals_count` | Count of reservations in the caller's hotel with `arrival_date` equal to today (server date). |
| `today_arrivals` | The **full reservation objects** for the same set (the `ReservationResource` shape), not just ids. Each has `rooms` (every room line, with its `room_type` and `room`) and `room_summary` loaded (see [Rooms on arrivals and departures](#rooms-on-arrivals-and-departures) below), but **not** `guest` or `hotel`; resolve guest names from data you already have if needed. There is no `room_id` / `room` field any more (removed 2026-09-23). |
| `today_departures_count` | Same as `today_arrivals_count`, but for `departure_date`. |
| `today_departures` | Same shape as `today_arrivals`, filtered by `departure_date` instead of `arrival_date`. |
| `vip_guests_count` | Number of entries in `vip_guests`. |
| `vip_guests` | Guests flagged `is_vip` at the caller's hotel who are checked in now (a stay with `status: in_house`) or due to arrive today (`status: expected` with `planned_arrival_date` today), ordered by first name. Each entry has `id`, `first_name`, `last_name`, `preferred_language` and `stays`. `stays` holds only those matching stays, each with `room` loaded; `room` can be `null`. **No email or phone number:** this endpoint is open to every hotel user, and guest contact details are admin-only. Not affected by `?date=`. For every VIP guest, use `GET /api/guest?filter[is_vip]=true`. |
| `occupancy` | See [Occupancy Object](#occupancy-object) below. **Replaces** the old flat `occupancy_percentage` field. |
| `booking_value_today` | Sum of `reservation_value` of the reservations **created today** (`created_at`, not `arrival_date`), cancelled ones included, **one entry per currency** and never added together: the hotel's own first, then by code. With nothing to count, one `"0.00"` entry in the hotel's currency. |
| `received_today` | Money the hotel received today: the sum of its sales (every category, reservation payments included) with `sold_at` on the hotel's current day, in its own timezone, voided ones left out, in the same per-currency shape. **`null` for a user without `sales.view`**: hide the figure. Never cached, so a payment shows at once. Not affected by `?date=`. |

#### Occupancy Object

```json
{
  "date": "2026-08-26",
  "occupied_rooms": 5,
  "total_rooms": 8,
  "percentage": 62.5,
  "basis": "room_status_snapshot",
  "as_of": "2026-08-26T14:03:11+00:00",
  "historical_supported": true
}
```

- `GET /api/dashboard` accepts an optional `?date=YYYY-MM-DD` query parameter.
- **When `date` is omitted, or equals today:** `occupied_rooms` and `percentage` reflect the live `rooms.status` snapshot — `basis: "room_status_snapshot"`. `percentage` is `occupied rooms / total rooms * 100`, rounded to 2 decimals, or `0` if the hotel has no rooms at all (not `null`, not an error). This stays a real-time snapshot on purpose (e.g. a room marked under maintenance shows up immediately, with no dependency on stay data).
- **When `date` is any other value (past or future):** occupancy is now computed from `stays` — `basis: "stay_events"`. A stay counts on that date when its status is `in_house` or `departed` and the date falls within its *planned* arrival/departure window (`arrival_date <= date < departure_date` — departure day itself doesn't count, since a guest leaving on the 5th didn't sleep there that night). Each counting stay adds as many rooms as its reservation has live room lines (a 3-room reservation counts 3), and at least 1. `occupied_rooms`/`percentage` are real numbers now, not `null` — **breaking change** from the WP-0/WP-1 behavior, which returned `null` for any non-today date because there was no historical data source yet.
- `date` always echoes back the date the occupancy figures apply to (today's date if the param was omitted).
- `historical_supported` is now always `true`.

#### Rooms on arrivals and departures

A reservation can book several rooms, so each entry has a `rooms` array (one line per booked room, cancelled lines included for history) and a `room_summary` (live lines counted per room type, e.g. `2 × Deluxe`). A line's `room` is **`null`** until a physical room is assigned, so always null-check before reading `rooms[i].room.room_number` in the UI (e.g. an arrivals-board widget), and skip lines whose `status` is `cancelled`.

#### Reservation counts are **not** further filtered by status

`today_arrivals` / `today_departures` include reservations of **any** `status` (`pending`, `confirmed`, `checked_in`, `checked_out`, `cancelled`) whose date falls on today — including already-cancelled ones. If your "today's arrivals" widget should exclude cancelled reservations, filter `status !== 'cancelled'` client-side; the backend does not do this for you.

#### `occupancy.percentage` reflects real-time room `status`, not reservation dates

For a today (or omitted) `date`, this is a live snapshot of how many `rooms` rows currently have `status: occupied` right now, out of the hotel's total room count. See [Reservations API Documentation § Status Values](/D:/Hospitality%20Ecosystem/docs/reservations-api-documentation.md#status-values) for how a room's `status` gets kept in sync with its stay — `checked_in` occupies the room, `checked_out`/`cancelled` frees it back to `available` automatically (fixed as of Phase 1 WP-2; it used to only ever occupy, never free).

## Error: No Associated Hotel

Custom `message/code/body` wrapper:

HTTP `403`:

```json
{
  "message": "You do not belong to any hotel.",
  "code": 403,
  "body": null
}
```

Treat this the same as other "no hotel" errors elsewhere in this API (e.g. [AI Insights](/D:/Hospitality%20Ecosystem/docs/ai-insights-api-documentation.md#error-no-associated-hotel), [User Management create](/D:/Hospitality%20Ecosystem/docs/user-management-api-documentation.md#error-no-associated-hotel)) — most likely means a user whose `hotel_id` hasn't been set; don't build a "your hotel has no data yet" empty state around it.

## Example cURL Request

```bash
curl -X GET http://your-domain.com/api/dashboard \
  -H "Accept: application/json" \
  -H "X-API-KEY: YOUR_API_KEY" \
  -H "Authorization: Bearer USER_LOGIN_TOKEN"
```

## Summary for the Frontend

- `GET /api/dashboard` — always returns the caller's own hotel's summary — plus an optional `?date=YYYY-MM-DD` that currently only affects the `occupancy` object (see below).
- Open to **any authenticated hotel user**, not just admins — unlike most of this API, there's no role gate here.
- `today_arrivals`/`today_departures` are full reservation objects (with `rooms` and `room_summary`, not `guest`), not just counts — use the paired `*_count` fields for KPI tiles and the arrays for a table/list widget.
- These arrival/departure lists are **not** status-filtered — cancelled reservations for today still show up; filter client-side if that matters for the widget.
- Rooms on a reservation are in `rooms[]`; a line's `room` can be `null` (unassigned) — null-check before reading `rooms[i].room.room_number`.
- **New:** `vip_guests` / `vip_guests_count` list VIP guests checked in now or arriving today, with their current stay and room, for a VIP widget. They carry no contact details.
- **Breaking change:** the old flat `occupancy_percentage` and `revenue_today` fields are gone. `occupancy_percentage` is now `occupancy.percentage`. `revenue_today` is renamed `booking_value_today` (same value, honest name) — the old name implied money received, which is what `received_today` is for.
- *2026-12-26, breaking:* `room_revenue_today` is removed. It was the full agreed value of every stay in house, whatever had been paid. Use `received_today`.
- *2026-12-27 (spec 052), breaking:* `booking_value_today` is a list of `{ currency, amount }`, not a single number. Show one figure per entry, in its own currency.
- **`occupancy` now works for any date** (Phase 1 WP-2 shipped): `occupancy.occupied_rooms`/`percentage` are real numbers for a past/future `?date=` too (computed from `stays`, `basis: "stay_events"`), not `null` like they briefly were.
- A user with no hotel gets a `403`, not an empty dashboard. So does a super admin's own token, with `Super admins use /api/superadmin.`

## Related Docs

- [Reservations API Documentation](/D:/Hospitality%20Ecosystem/docs/reservations-api-documentation.md)
- [Room API Documentation](/D:/Hospitality%20Ecosystem/docs/room-api-documentation.md)
- [Task Management API Documentation](/D:/Hospitality%20Ecosystem/docs/task-management-api-documentation.md)
