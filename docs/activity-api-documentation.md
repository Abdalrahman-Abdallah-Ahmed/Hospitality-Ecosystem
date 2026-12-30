# Activity API Documentation

> **Language (spec 053):** `message` and `errors` follow the `X-Locale` header; codes and data never change. See [localization.md](localization.md).

This document describes the hotel **activity** and **activity category** management APIs — the admin-facing CRUD endpoints (`index`, `store`, `show`, `update`, `destroy`) defined by `App\Http\Controllers\Activities\ActivityController` / `App\Policies\ActivityPolicy` and `App\Http\Controllers\Activities\ActivityCategoryController` / `App\Policies\ActivityCategoryPolicy`.

An activity is something a hotel sells to guests beyond the room itself (spa treatment, airport transfer, breakfast buffet, etc.), optionally grouped under an activity category (e.g. "Wellness", "Transport"). Build the category picker first — an activity's `category_id` references it — but categories aren't required; an activity can exist with none.

> **Super admins (spec 028, 2026-11-10):** a super admin's own token gets `403` `Super admins use /api/superadmin.` on every endpoint in this document, before any record is looked up. A super admin reaches a hotel only through an [impersonation session](superadmin-impersonation-api-documentation.md), which acts as the hotel user with that user's permissions.

## Base URL

All endpoints below are defined in `routes/api.php`, served under:

`/api`

Examples:

- `GET /api/activity`, `POST /api/activity`, `GET /api/activity/{id}`, `PUT /api/activity/{id}`, `DELETE /api/activity/{id}`
- `GET /api/activity-category`, `POST /api/activity-category`, `GET /api/activity-category/{id}`, `PUT /api/activity-category/{id}`, `DELETE /api/activity-category/{id}`

## Required Headers

Every request below needs all three:

```http
X-API-KEY: {your_api_key}
Authorization: Bearer {login_token}
Accept: application/json
Content-Type: application/json
```

- `X-API-KEY` is checked by the `api.key` middleware.
- `Authorization: Bearer {login_token}` is required because every activity route is inside `auth:sanctum`. Get this token from `POST /api/login` (see `docs/auth-api-documentation.md`) — the token is at `body.token` in that response.
- Without a valid bearer token, the API returns HTTP `401 Unauthenticated.` before any controller/policy logic runs.

## Who Can Call These Endpoints

> **Staff roles (2026-09-15):** the `employee` rules below are the defaults for an employee without a [staff role](/D:/Hospitality%20Ecosystem/docs/staff-roles-api-documentation.md). A role replaces them, always within the employee's own hotel: `activities.view` (index, show), `activities.create`, `activities.update`, `activities.delete`, and `activity_categories.view`, `.create`, `.update`, `.delete`.

Both resources follow the same shape: `App\Policies\ActivityPolicy` / `App\Policies\ActivityCategoryPolicy`.

| Resource | Action | Rule |
| --- | --- | --- |
| Activity | `index` | `role` must be `admin` or `employee`. |
| Activity | `show` | `role` must be `admin` or `employee`, **and** the activity's `hotel_id` must equal the caller's own hotel. |
| Activity | `store` | `role` must be `admin`. |
| Activity | `update`, `destroy` | `role` must be `admin`, **and** the activity's `hotel_id` must equal the caller's own hotel. |
| Activity Category | `index`, `store` | `role` must be `admin`. |
| Activity Category | `show`, `update`, `destroy` | `role` must be `admin`, **and** the category's `hotel_id` must equal the caller's own hotel. |

Practical implications for the UI:

- An `employee` can list and view activities (for the booking form's activity picker) but gets `403` on every write, and on every activity-category endpoint. Hide the management screens for them.
- A `403` on `show`/`update`/`destroy` for a specific id most likely means the id belongs to a different hotel (e.g. a stale link/bookmark) — show a "not found or not yours" style message rather than a raw permission error.
- Both `index` queries are separately scoped to `where('hotel_id', <the user's hotel>)`, so the list only ever contains rows for the user's own hotel.

## Response Format

Successful custom API responses use this structure:

```json
{
  "message": "Some message",
  "code": 200,
  "body": {}
}
```

- `message`: human-readable message, safe to show in a toast.
- `code`: repeats the HTTP status code.
- `body`: the actual payload (an activity object, a paginated list, or `null`).

**Validation errors (`422`) and Laravel's own authorization/not-found failures are exceptions to this** — they use Laravel's default shapes, not the `message/code/body` wrapper. See [Error Shapes](#error-shapes).

## The Activity Object

Every endpoint that returns an activity (`index`, `store`, `show`, `update`) eager-loads and embeds its **`category`** — you don't need a separate lookup to show the category name on an activity row/detail view. No other relation (e.g. `hotel`) is eager-loaded:

```json
{
  "id": "019fc000-4444-7000-9000-abcdef123456",
  "hotel_id": "019f9b37-c265-726d-a6fe-f7eaa7852636",
  "category_id": "019fabcd-1234-7000-9000-123456789abc",
  "name": "Airport Pickup",
  "description": "Private airport transfer for guests.",
  "price": "35.50",
  "price_basis": "per_person",
  "currency": "USD",
  "is_active": true,
  "available_from": "2026-10-01",
  "available_until": "2027-04-30",
  "operating_hours": {
    "monday": [
      { "start": "09:00", "end": "12:00" },
      { "start": "14:00", "end": "18:00" }
    ],
    "saturday": [{ "start": "10:00", "end": "16:00" }]
  },
  "unavailable_periods": [
    { "start_date": "2026-12-24", "end_date": "2026-12-26", "reason": "Holiday closure" }
  ],
  "audience": "family",
  "duration_days": null,
  "daily_capacity": 12,
  "created_at": "2026-08-01T10:00:00.000000Z",
  "updated_at": "2026-08-01T10:00:00.000000Z",
  "category": {
    "id": "019fabcd-1234-7000-9000-123456789abc",
    "hotel_id": "019f9b37-c265-726d-a6fe-f7eaa7852636",
    "name": "Wellness & Spa",
    "slug": "wellness-spa",
    "description": "Massages, spa treatments, and relaxation sessions.",
    "created_at": "2026-08-01T10:00:00.000000Z",
    "updated_at": "2026-08-01T10:00:00.000000Z"
  }
}
```

Field notes for the UI:

- `id`, `hotel_id`, and `category_id` are UUID strings, not integers.
- `price_basis` says what `price` covers: `per_person` (multiplied by the party) or `per_booking` (one price for the whole party). *Added 2026-12-21*; activities made before are `per_person`. Show it next to every price.
- `price` is cast as `decimal:2` — it comes back as a **string** (e.g. `"35.50"`), not a JSON number. Parse it before doing math on it.
- `currency` is set by the server (spec 052): the hotel's currency when the activity is created, and again when its `price` changes. It cannot be sent.
- **Activities use `SoftDeletes`** — `DELETE` sets `deleted_at`, it does not remove the row (unlike rooms, which hard-delete). A deleted activity simply stops showing up in `index`/`show`. `deleted_at` is not part of the response body (`ActivityResource` doesn't output it).
- `category_id` is nullable — an activity can exist with no category, in which case **`category` comes back as `null`**, not an object. Always null-check `activity.category` before reading `activity.category.name`. Populate the category picker itself from [`GET /api/activity-category`](#activity-category-api) (this embedded object is read-only convenience, not a substitute for the picker list).
- `available_from`, `available_until`, `operating_hours`, and `unavailable_periods` describe when the activity can be done. Each one is `null` when not set, and `null` means no restriction. See [Activity Timeframe](#activity-timeframe).
- `audience`, `duration_days`, and `daily_capacity` tell the WhatsApp concierge who an activity suits, how many days it takes, and how many people it can take per day. Each one is `null` when not set, and `null` means "unknown". See [Pitching Attributes](#pitching-attributes).

## Activity Timeframe

*Added 2026-09-18.* Four optional fields describe when an activity can be done. They are additive: existing activities have all four set to `null` and stay available at any time.

| Field | Format | Meaning |
| --- | --- | --- |
| `available_from` | `"Y-m-d"` date or `null` | First day of the season the activity is offered. `null` = no start limit. |
| `available_until` | `"Y-m-d"` date or `null` | Last day of the season (inclusive). `null` = no end limit. Must be on or after `available_from`. |
| `operating_hours` | object keyed by weekday, or `null` | Working hours. Each key is one of `monday` … `sunday` and holds a list of `{ "start": "HH:MM", "end": "HH:MM" }` slots. |
| `unavailable_periods` | list, or `null` | Date ranges when the activity is closed (maintenance, holidays, private events). Each item is `{ "start_date": "Y-m-d", "end_date": "Y-m-d", "reason": "..." }`. |

How to read `operating_hours`:

- `null` means no fixed hours: the activity is available at any time of day, every day.
- Once it is an object, a weekday that is **missing or has an empty list is closed** that day.
- A day can have several slots, for example a lunch break (`09:00–12:00` and `14:00–18:00`).
- Times are 24-hour `HH:MM` in the **hotel's own timezone** (`hotels.timezone`), not UTC.
- `end` must be after `start`, so a slot can't run past midnight. Use `23:59` for "until midnight". Slots on the same day must not overlap, but can meet (`12:00` end, `12:00` start).

How to read `unavailable_periods`:

- `start_date` and `end_date` are both inclusive whole days in the hotel's timezone. For a one-day closure, set both to the same date.
- `reason` is optional free text (max 255), for showing to staff or guests.
- The order of the list has no meaning.

Validation errors come back as standard `422` responses. They are keyed by path, so the frontend can attach them to the right row:

| Problem | Error key |
| --- | --- |
| Unknown weekday key | `operating_hours` |
| Bad time format, or `end` not after `start` | `operating_hours.monday.0.start` / `operating_hours.monday.0.end` |
| Overlapping slots on one day | `operating_hours.monday` |
| `available_until` before `available_from` | `available_until` (on update, this is checked against the stored value of the field you didn't send) |
| Bad or reversed period dates | `unavailable_periods.0.start_date` / `unavailable_periods.0.end_date` |
| `unavailable_periods` sent as an object instead of a list | `unavailable_periods` |

*Since 2026-10-05* these fields **gate bookings**: a booking for the activity is refused for a date out of season, inside a closure period, on a closed weekday, or at a time outside that day's slots. Each slot bounds the **start** time (from `start` up to, not including, `end`). See [Activity Availability](#6-activity-availability) and the booking rules in [booking-entity-documentation.md](/D:/Hospitality%20Ecosystem/docs/booking-entity-documentation.md#availability-at-booking-time).

## Pitching Attributes

*Added 2026-09-19.* Three optional fields help the WhatsApp concierge decide which activity to suggest to a guest. Existing activities have all three set to `null`.

**`null` means "unknown", and an unknown never blocks an activity.** A hotel that leaves them empty gets the same behaviour as before. A hotel that fills them in gets better suggestions.

| Field | Format | Meaning |
| --- | --- | --- |
| `audience` | `"all"`, `"family"`, `"adults_only"`, or `null` | Who the activity is designed for. `family` = designed with children in mind. `adults_only` = not suitable for, or not open to, children. `null` = not stated (different from `all`). Only affects the **order** of suggestions, and never hides an activity: parents may want the couples' spa while the children are at kids' club. |
| `duration_days` | integer 1–30, or `null` | How many **consecutive** days the activity takes (a 3-day diving course = `3`). `null` is treated as a single-day activity. A guest who does not have enough open days left before departure is not offered it. |
| `daily_capacity` | integer ≥ 1, or `null` | How many people the activity can take per day. A day is full when the `pax` on that day's non-cancelled bookings reaches this number. `null` = unknown, and the activity is never treated as full. `0` is rejected, because it would mean "full every day". |

`daily_capacity` is one daily limit shared by every slot of the day, not a per-slot timetable. *Since 2026-10-05* it **gates bookings**: pending, confirmed and realised bookings hold their `pax`, and a booking that would go past it is refused unless staff with `bookings.override_capacity` override it. A multi-day activity (`duration_days`) holds its party on every day it covers, and needs places and an open day on each.

Validation errors come back as standard `422` responses keyed by the field name (`audience`, `duration_days`, `daily_capacity`).

**Please don't pre-fill `audience` from the category name.** "Kids Club" looks obvious, but "Adventure" does not, and a guessed value looks exactly like one a person chose. Leave it `null` until someone at the hotel sets it.

## 1. List Activities

### Endpoint

`GET /api/activity`

### Query Parameters

All optional, same generic behavior as every other list endpoint in this API:

| Param | Type | Example | Behavior |
| --- | --- | --- | --- |
| `filter[<column>]` | string, or array for multiple values | `filter[is_active]=1` | Exact match on any real `activities` column. `filter[category_id][]=a&filter[category_id][]=b` matches either. |
| `search` | string | `search=airport` | Partial (`LIKE %term%`) match across the activity's string/text columns: `name`, `description`, `currency`. (`hotel_id`/`category_id` are UUID columns, not string/text, so they're excluded from free-text search — use `filter[category_id]=` for an exact match instead.) |
| `sort` | string | `sort=-created_at` | Sort by a real column. Prefix with `-` for descending. |
| `page` | integer | `page=2` | Page number, 1-indexed. |
| `per_page` | integer, 1–100 | `per_page=25` | Page size. Defaults to 15. |

`filter`/`sort` are validated against the activities table's real columns: `id`, `hotel_id`, `category_id`, `name`, `description`, `price`, `price_basis`, `currency`, `is_active`, `available_from`, `available_until`, `operating_hours`, `unavailable_periods`, `audience`, `duration_days`, `daily_capacity`, `created_at`, `updated_at`, `deleted_at`. An unknown key in either returns a `422`. Only filter or sort on the two date columns (e.g. `sort=available_from`). `operating_hours` and `unavailable_periods` are JSON and can't be matched usefully.

### Example Request

```
GET /api/activity?filter[is_active]=1&search=airport&sort=-created_at&per_page=20&page=1
```

### Success Response

HTTP `200 OK`. `body` is a Laravel paginator object:

```json
{
  "message": "Activities fetched successfully.",
  "code": 200,
  "body": {
    "current_page": 1,
    "data": [
      { "...": "one activity object, shape as above" }
    ],
    "first_page_url": "http://your-domain.com/api/activity?page=1",
    "from": 1,
    "last_page": 1,
    "last_page_url": "http://your-domain.com/api/activity?page=1",
    "links": [ { "url": null, "label": "&laquo; Previous", "page": null, "active": false } ],
    "next_page_url": null,
    "path": "http://your-domain.com/api/activity",
    "per_page": 15,
    "prev_page_url": null,
    "to": 1,
    "total": 1
  }
}
```

For the UI: read the list from `body.data`, and drive pagination controls from `body.current_page`, `body.last_page`, and `body.total`.

### Error: Unknown Filter/Sort Column

HTTP `422`:

```json
{
  "message": "The given data was invalid.",
  "errors": {
    "filter.not_a_column": ["Unknown filter column [not_a_column]."]
  }
}
```

## Export Activities

*Added 2026-11-03 (spec 021).* Downloads the list as a file, filtered and sorted exactly as the list is, every page included.

### Endpoint

```
GET /api/activity/export
```

Requires `activities.export` (admins have it; employees only through a staff role — it is not a default, and the view permission alone is not enough). At most **10 exports per user per minute**, shared by all four list exports.

### Query Parameters

| Parameter | Type | Description |
|-----------|------|-------------|
| `format` | string | `csv` (default), `xlsx` or `sql` |
| `search`, `sort`, `filter[...]` | | Same as the list |
| `page`, `per_page` | | Accepted and ignored: the export covers every page |

### Success Response — `200 OK`

The file itself, not the JSON envelope, named `<module>-<hotel>-<YYYYMMDD-HHMM>.<ext>` (`Content-Disposition: attachment`).

| Format | Content-Type | Content |
|--------|--------------|---------|
| `csv` | `text/csv; charset=UTF-8` | UTF-8 with BOM, header row, one row per record. Text starting with `=` or `@`, or with `+`/`-` followed by anything other than a number (so phone numbers and negative amounts are left alone), is prefixed with `'` so spreadsheet programs never run it as a formula. Date-times are in the hotel's time zone |
| `xlsx` | `application/vnd.openxmlformats-officedocument.spreadsheetml.sheet` | One sheet. Dates are real dates, date-times are in the hotel's time zone, amounts and counts are numbers, text is stored as text |
| `sql` | `application/sql; charset=UTF-8` | PostgreSQL: a `--` comment header, one `INSERT` per record inside `BEGIN; … COMMIT;`, and a closing `-- Rows written: N`. Every stored column as stored (timestamps in UTC), ids and foreign keys included |

No matching records gives a header row only (CSV/Excel) or no `INSERT`s (SQL).

Columns (CSV and Excel), in order: Name, Category, Description, Price, Price Basis (*added 2026-12-21*), Currency, Active (Yes/No), Available From, Available Until, Audience, Duration (Days), Daily Capacity, Created At.

### Errors

| Code | When |
|------|------|
| `403` | No `activities.export` |
| `422` | Unknown `format`, filter column or sort column (standard validation error shape). Checked after the permission, so a user without it only ever sees `403` |
| `422` | More records match than the export limit (10,000 by default, `EXPORT_MAX_ROWS`). Nothing is cut short: narrow the filters. Body: `{ "matching": 12345, "max_rows": 10000 }` |
| `429` | More than 10 exports by this user in the last minute |

```json
{
  "message": "This export matches 12345 records; the limit is 10000. Narrow the filters and try again.",
  "code": 422,
  "body": { "matching": 12345, "max_rows": 10000 }
}
```

### Audit

Each export writes a `hotel.<module>_exported` entry (who, hotel, format, the search/sort/filters used, `row_count`) when the download starts, so it records an export that was started; `row_count` is the records matching at that moment (a record written while a CSV or SQL file streams can make the file differ by that record; the SQL file's last line says how many it holds). A refusal over the limit writes `hotel.<module>_export_refused` with `matching` and `max_rows`. No record content is stored in either.

## 2. Create an Activity

To add or change many at once from a spreadsheet, see [imports](imports-api-documentation.md) (`kind: "activities"`).

### Endpoint

`POST /api/activity`

### Request Body

```json
{
  "hotel_id": "any-valid-hotel-uuid",
  "category_id": "019fabcd-1234-7000-9000-123456789abc",
  "name": "Airport Pickup",
  "description": "Private airport transfer for guests.",
  "price": 35.5,
  "currency": "USD",
  "is_active": true,
  "available_from": "2026-10-01",
  "available_until": "2027-04-30",
  "operating_hours": {
    "monday": [{ "start": "09:00", "end": "17:00" }]
  },
  "unavailable_periods": [
    { "start_date": "2026-12-24", "end_date": "2026-12-26", "reason": "Holiday closure" }
  ],
  "audience": "all",
  "duration_days": null,
  "daily_capacity": 4
}
```

### Validation Rules

| Field | Rules |
| --- | --- |
| `hotel_id` | **Required by validation** (`exists:hotels,id`) but **always ignored** — the backend overwrites it with the caller's own hotel before saving. You must still send *some* valid hotel id or you'll get a `422` for a missing field; simplest is to send the caller's own `hotel_id`. |
| `category_id` | optional, uuid, `exists:activity_categories,id`. If provided, **must belong to the caller's own hotel**, or you get `403` (see below). |
| `name` | required, string, max 255. No uniqueness constraint. |
| `description` | optional, string. |
| `price` | optional, numeric. Defaults to `0` at the database level if omitted. |
| `price_basis` | optional, `per_person` (default) or `per_booking`; never `null`. Changing it does not change bookings already taken. |
| `currency` | **refused** (`422`): an activity is priced in the hotel's currency (spec 052). |
| `is_active` | optional, boolean. Defaults to `true` if omitted. |
| `available_from`, `available_until` | optional, `Y-m-d` date or `null`. `available_until` must be on or after `available_from`. |
| `operating_hours` | optional, object keyed by weekday, or `null`. See [Activity Timeframe](#activity-timeframe). |
| `unavailable_periods` | optional, list of `{start_date, end_date, reason}`, or `null`. See [Activity Timeframe](#activity-timeframe). |
| `audience` | optional, one of `all`, `family`, `adults_only`, or `null`. See [Pitching Attributes](#pitching-attributes). |
| `duration_days` | optional, integer 1–30, or `null`. |
| `daily_capacity` | optional, integer ≥ 1, or `null`. |

**Important — hotel scoping:** unlike `room`/`guest` (which reject a mismatched `hotel_id` with a `403`), `activity` follows the same pattern as `team`/`task-category`/`task`: whatever `hotel_id` you send is **discarded**, and the record is always created under the caller's own hotel. Auto-fill and hide this field rather than trying to validate it client-side.

### Error: Missing Required Fields

HTTP `422`:

```json
{
  "message": "The given data was invalid.",
  "errors": {
    "name": ["The name field is required."]
  }
}
```

### Error: No Associated Hotel

HTTP `403`, custom wrapper:

```json
{
  "message": "You do not belong to any hotel.",
  "code": 403,
  "body": null
}
```

### Error: Category Belongs to a Different Hotel

HTTP `403`, custom wrapper — note the message names the **relation**, not the field:

```json
{
  "message": "The selected activityCategories does not belong to you.",
  "code": 403,
  "body": null
}
```

Treat this as a form-level error on the category picker (don't try to map the string `"activityCategories"` to anything user-facing — just surface a generic "selected category isn't yours" message).

### Success Response

HTTP `201 Created`. `body` is an [activity object](#the-activity-object).

## 3. Get a Single Activity

### Endpoint

`GET /api/activity/{id}`

### Success Response

HTTP `200 OK`. `body` is an [activity object](#the-activity-object).

### Error: Not Found

HTTP `404` if the id doesn't exist at all — Laravel's default model-not-found response, not the custom wrapper:

```json
{ "message": "No query results for model [App\\Models\\Activity] {id}" }
```

### Error: Belongs to a Different Hotel

HTTP `403` if the activity exists but belongs to a different hotel than the logged-in admin's, or the caller isn't `admin` — Laravel's default authorization-failure response, not the custom wrapper:

```json
{ "message": "This action is unauthorized." }
```

Treat this the same as a `404` in the UI.

## 4. Update an Activity

### Endpoint

`PUT /api/activity/{id}` (or `PATCH`, same behavior)

### Request Body

Send only the fields you want to change — every field is optional on update:

```json
{
  "price": 40,
  "is_active": false
}
```

### Validation Rules

Same field-level rules as [create](#validation-rules), except every field is optional (`sometimes` instead of `required`).

`operating_hours` and `unavailable_periods` are **replaced as a whole**, not merged. To change one day's hours, send the full weekly object. Send `null` to clear a timeframe field.

**`hotel_id` is still forced server-side** to the caller's own hotel on every update, exactly like create — you cannot reassign an activity to a different hotel through this endpoint, even though the target activity's authorization already required it to match your hotel anyway.

**`category_id`, if sent, is re-validated against the caller's hotel** the same way as create — same `403`/`"activityCategories"` error on mismatch.

### Success Response

HTTP `200 OK`. `body` is the updated [activity object](#the-activity-object).

### Affected bookings

*Added 2026-12-22 (spec 048).* When the change touches `is_active`, the season, `unavailable_periods` or `operating_hours`, or lowers `daily_capacity`, the body also has `affected_bookings`: the upcoming pending and confirmed bookings that no longer fit.

```json
"affected_bookings": {
  "count": 3,
  "closed": [
    { "id": "…", "reference": "DCB-4K2P", "item_name": "Snorkeling trip",
      "scheduled_date": "2027-01-12", "scheduled_time": "10:00", "pax": 3,
      "status": "confirmed", "charge_model": "folio",
      "guest": { "id": "…", "first_name": "Mona", "last_name": "Adel" } }
  ],
  "over_capacity": [
    { "date": "2027-01-14", "capacity": 5, "booked": 8, "over_by": 3, "bookings": ["…same shape…"] }
  ]
}
```

- It is a warning only. The change is saved, no booking changes and no guest is told. Move or cancel the bookings yourself.
- `over_capacity` lists **all** live bookings of a day that is over, since the system does not choose who loses their place. `count` counts each booking once.
- Without `bookings.view` the block is `{ "count": 3 }`.
- Any other change has no `affected_bookings`.

### Error: Not Found / Wrong Hotel

Same as [show](#3-get-a-single-activity): `404` if the id doesn't exist, `403` if it belongs to a different hotel or the caller isn't `admin`.

## 5. Delete an Activity

### Endpoint

`DELETE /api/activity/{id}`

This is a **soft delete** — `deleted_at` is set, the row is not removed. A deleted activity simply stops appearing in `index`/`show` results; there is no restore endpoint exposed here.

### Success Response

HTTP `200 OK`:

```json
{
  "message": "Activity deleted successfully.",
  "code": 200,
  "body": { "affected_bookings": { "count": 0, "closed": [], "over_capacity": [] } }
}
```

`body` was `null` before 2026-12-22. `closed` lists the activity's upcoming live bookings, as in [Affected bookings](#affected-bookings); they are not cancelled.

### Error: Not Found / Wrong Hotel

Same as [show](#3-get-a-single-activity): `404` if the id doesn't exist, `403` if it belongs to a different hotel or the caller isn't `admin`.

---

## 6. Activity Availability

*Added 2026-10-05.* Whether the activity runs, and how many places it has left, on each date of a range. It is the data behind the booking calendar, and it uses the same rules as the booking check, so a date shown with `remaining: N` takes a booking of `N` people.

### Endpoint

```
GET /api/activity/{id}/availability?from=YYYY-MM-DD&to=YYYY-MM-DD
```

Needs `activities.view`. Another hotel's activity is a `403`.

| Query | Rules |
| --- | --- |
| `from` | **required**, `YYYY-MM-DD` (hotel-local) |
| `to` | optional, on or after `from`, at most **31 days** inclusive. Defaults to `from`. |

Past dates are allowed, for showing history; each day says whether it is past.

### Success Response — `200 OK`

```json
{
  "message": "Activity availability fetched successfully.",
  "code": 200,
  "body": {
    "activity_id": "…",
    "daily_capacity": 12,
    "duration_days": 1,
    "days": [
      {
        "date": "2026-10-09",
        "open": true,
        "reason": null,
        "closure_reason": null,
        "windows": [{ "start": "17:00", "end": "19:00" }],
        "capacity": 12,
        "booked": 5,
        "remaining": 7,
        "past": false,
        "has_bookings_while_closed": false
      }
    ]
  }
}
```

| Field | Meaning |
| --- | --- |
| `open` | The activity runs that day by its own rules (active, in season, no closure, open that weekday). It does not consider places or whether the day is past. |
| `reason` | Why a day is closed (`inactive`, `out_of_season`, `closure_period`, `closed_weekday`), `fully_booked` for an open day with no places left, or `past_time` for today once its last window has ended (*added 2026-12-21*; `past` is then `true`). |
| `closure_reason` | The closure period's reason, when there is one. |
| `windows` | That weekday's slots. Empty when the activity has no hours (open all day) or is closed that weekday. |
| `booked` | People held on that date by pending, confirmed and realised bookings. |
| `remaining` | Places a booking **starting** that date can still take (for a multi-day activity, the tightest day it covers). Can be `0` or less when capacity was lowered after bookings were taken. `null` when the activity has no capacity. |
| `has_bookings_while_closed` | The day is closed by the activity's rules but still has bookings, for example after a closure was added. Staff should contact those guests: their bookings are not cancelled automatically. |

### Error: Bad Range — `422`

A missing or badly formatted `from`, a `to` before `from`, or a range longer than 31 days (keyed `to`).

## Activity Category API

Endpoints defined by `App\Http\Controllers\Activities\ActivityCategoryController`, gated by `App\Policies\ActivityCategoryPolicy`.

### The Activity Category Object

**No relations are eager-loaded** — same convention as the activity object:

```json
{
  "id": "019fabcd-1234-7000-9000-123456789abc",
  "hotel_id": "019f9b37-c265-726d-a6fe-f7eaa7852636",
  "name": "Wellness",
  "slug": "wellness",
  "description": "Spa and wellness experiences.",
  "created_at": "2026-08-01T10:00:00.000000Z",
  "updated_at": "2026-08-01T10:00:00.000000Z"
}
```

- `slug` and `description` are both nullable free text — no uniqueness constraint on `slug`, and it isn't auto-generated from `name` server-side, so generate/validate it client-side if your UI needs one.
- **No `SoftDeletes`** — `DELETE` is a hard delete, unlike Activity. Deleting a category that activities still reference does **not** cascade-delete those activities: `activities.category_id` uses `nullOnDelete()`, so they're left with `category_id: null` instead of erroring. Warn the user before deleting a category that's still in use, if your product cares about that.

### C.1 List Activity Categories — `GET /api/activity-category`

Same generic `filter`/`search`/`sort`/`page`/`per_page` params as everywhere else in this API. Filterable/sortable columns: `id`, `hotel_id`, `name`, `slug`, `description`, `created_at`, `updated_at`. Searchable (string/text) columns: `name`, `slug`, `description`.

Success: `200`, `body` is a paginator (same shape as [List Activities](#success-response)) whose `data` is an array of [activity category objects](#the-activity-category-object).

### C.2 Create an Activity Category — `POST /api/activity-category`

```json
{
  "hotel_id": "any-valid-hotel-uuid",
  "name": "Wellness",
  "slug": "wellness",
  "description": "Spa and wellness experiences."
}
```

| Field | Rules |
| --- | --- |
| `hotel_id` | **Required by validation** (`exists:hotels,id`) but **always ignored** — overwritten server-side with the caller's own hotel, exactly like Activity. Send *some* valid hotel id (simplest: the caller's own) or you'll get a `422` for a missing field. |
| `name` | required, string, max 255. No uniqueness constraint — two categories in the same hotel can share a name. |
| `slug` | optional, string, max 255. |
| `description` | optional, string. |

**No associated hotel:** if the caller has no hotel, you get the custom wrapper: `{"message": "You do not belong to any hotel.", "code": 403, "body": null}`.

Success: `201`, `body` is the created [activity category object](#the-activity-category-object).

### C.3 Get a Single Activity Category — `GET /api/activity-category/{id}`

Success: `200`, `body` is the [activity category object](#the-activity-category-object). `404` if the id doesn't exist; `403` (Laravel default, treat as not-found) if it belongs to a different hotel or the caller isn't `admin`.

### C.4 Update an Activity Category — `PUT /api/activity-category/{id}`

Same fields as create, all optional (partial update). **`hotel_id` in the payload is silently ignored** — the record keeps its own existing `hotel_id`; you cannot move a category to a different hotel through this endpoint.

Success: `200`, `body` is the updated [activity category object](#the-activity-category-object).

### C.5 Delete an Activity Category — `DELETE /api/activity-category/{id}`

Hard delete. Activities referencing this category have `category_id` set to `NULL` automatically (see [above](#the-activity-category-object)).

Success: `200`, `body: null`.

---

## Super Admin Caveats

None since spec 028 (2026-11-10): a super admin's own token gets `403` on every endpoint here, and the policy bypass this section described is gone. A super admin works on a hotel's activities and activity categories through an [impersonation session](superadmin-impersonation-api-documentation.md).

## Error Shapes

| Situation | HTTP | Shape |
| --- | --- | --- |
| Field-level validation failure (missing/wrong-type field, failed `exists` check) | `422` | Laravel default: `{"message": "The given data was invalid.", "errors": {"field": ["..."]}}` |
| No associated hotel | `403` | Custom wrapper: `{"message": "You do not belong to any hotel.", "code": 403, "body": null}` |
| Category belongs to a different hotel | `403` | Custom wrapper: `{"message": "The selected activityCategories does not belong to you.", "code": 403, "body": null}` |
| Wrong role, or record belongs to a different hotel (authorization failure) | `403` | Laravel default: `{"message": "This action is unauthorized."}` |
| Unknown id | `404` | Laravel default: `{"message": "No query results for model [App\\Models\\{Activity|ActivityCategory}] {id}"}` |
| Unknown `filter`/`sort` column | `422` | Laravel default, same shape as field validation |

Always check for an `errors` key to distinguish Laravel's native validation shape from this API's custom `message/code/body` wrapper — both can appear with `422`.

## Example cURL Requests

### List (filtered, searched, sorted, paginated)

```bash
curl -X GET "http://your-domain.com/api/activity?filter[is_active]=1&search=airport&sort=-created_at&per_page=20" \
  -H "Accept: application/json" \
  -H "X-API-KEY: YOUR_API_KEY" \
  -H "Authorization: Bearer USER_LOGIN_TOKEN"
```

### Create

```bash
curl -X POST http://your-domain.com/api/activity \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "X-API-KEY: YOUR_API_KEY" \
  -H "Authorization: Bearer USER_LOGIN_TOKEN" \
  -d '{
    "hotel_id": "YOUR_HOTEL_ID",
    "name": "Airport Pickup",
    "description": "Private airport transfer for guests.",
    "price": 35.5,
    "currency": "USD",
    "is_active": true
  }'
```

### Update (partial)

```bash
curl -X PUT http://your-domain.com/api/activity/019fc000-4444-7000-9000-abcdef123456 \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "X-API-KEY: YOUR_API_KEY" \
  -H "Authorization: Bearer USER_LOGIN_TOKEN" \
  -d '{ "price": 40, "is_active": false }'
```

### Delete

```bash
curl -X DELETE http://your-domain.com/api/activity/019fc000-4444-7000-9000-abcdef123456 \
  -H "Accept: application/json" \
  -H "X-API-KEY: YOUR_API_KEY" \
  -H "Authorization: Bearer USER_LOGIN_TOKEN"
```

### Create an Activity Category

```bash
curl -X POST http://your-domain.com/api/activity-category \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "X-API-KEY: YOUR_API_KEY" \
  -H "Authorization: Bearer USER_LOGIN_TOKEN" \
  -d '{
    "hotel_id": "YOUR_HOTEL_ID",
    "name": "Wellness",
    "slug": "wellness",
    "description": "Spa and wellness experiences."
  }'
```

## Summary for the Frontend

- Every request needs `X-API-KEY` and `Authorization: Bearer {login_token}`.
- `hotel_id` is required in the create request body (send the caller's own hotel id) but is **always overwritten server-side** on both create and update — you can never create or move an activity into a different hotel through this endpoint.
- List with `GET /api/activity`, filter with `filter[column]=value`, free-text search with `search=` (matches `name`/`description`/`currency` only), sort with `sort=column` / `sort=-column`, paginate with `page`/`per_page`.
- Every activity response embeds its `category` object (`null` if it has none) — no separate lookup needed to show the category name. Build the category *picker* itself from [`GET /api/activity-category`](#activity-category-api).
- `price` comes back as a **string** (`"35.50"`), not a number, due to the `decimal:2` cast — parse before doing math.
- There is no currency field on the activity form; show the record's `currency` beside its price.
- Deleting an activity is a **soft delete** (`deleted_at`); it simply disappears from list/show results.
- The optional timeframe fields (`available_from`, `available_until`, `operating_hours`, `unavailable_periods`) set the season, weekly working hours in hotel local time, and closed date ranges. `null` means no restriction. `operating_hours` and `unavailable_periods` are replaced whole on update. See [Activity Timeframe](#activity-timeframe).
- Treat `403` on `show`/`update`/`destroy` the same as `404` in the UI — it means "not yours" (or you're not an admin).
- A cross-hotel `category_id` error names the relation (`"activityCategories"`), not the field — show it as a form-level error, not tied to one input.
- Activity categories are a separate, simpler resource at `/api/activity-category` — no `SoftDeletes` (hard delete), no cross-hotel FK to validate beyond `hotel_id` itself, and `hotel_id` on update is silently ignored (kept as the record's existing value) rather than re-forced to the caller's hotel.

## Related Docs

- [Auth API Documentation](/D:/Hospitality%20Ecosystem/docs/auth-api-documentation.md)
- [Room API Documentation](/D:/Hospitality%20Ecosystem/docs/room-api-documentation.md)
- [Task Management API Documentation](/D:/Hospitality%20Ecosystem/docs/task-management-api-documentation.md)
- [Frontend Create Modules API Guide](/D:/Hospitality%20Ecosystem/docs/frontend-create-modules-api.md)
