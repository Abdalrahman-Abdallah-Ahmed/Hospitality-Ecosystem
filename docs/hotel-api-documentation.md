# Hotel API Documentation

This document describes the hotel management APIs, defined by `App\Http\Controllers\Core\HotelController` and gated by `App\Policies\HotelPolicy`.

It covers `index`, `show` and `update`. Creating and deleting a hotel moved to the super admin API on 2026-11-06: see [superadmin-accounts-api-documentation.md](superadmin-accounts-api-documentation.md). `POST /api/hotel` and `DELETE /api/hotel/{id}` now return `405` for everyone.

> **Super admins (spec 028, 2026-11-10):** a super admin's own token gets `403` `Super admins use /api/superadmin.` on every endpoint in this document, before any record is looked up. A super admin reaches a hotel only through an [impersonation session](superadmin-impersonation-api-documentation.md), which acts as the hotel user with that user's permissions.

## Important — This Is Not Where Most Hotels Get Created

When a new customer signs up, the hotel is created as part of **`POST /api/register`** (see `docs/register-api-update.md`, which supersedes the registration section in `docs/auth-api-documentation.md`), in the same transaction as the user account. The new user becomes the owner of the account created for that hotel. That endpoint is open to anyone registering themselves plus their hotel in one call.

A super admin onboards a customer, or restores a deleted hotel, with `POST /api/superadmin/accounts/{account}/hotels`. A normal "sign up and create my hotel" flow should use `/api/register`.

## Base URL

All endpoints below are defined in `routes/api.php`, so they are served under:

`/api`

Examples:

- `GET /api/hotel`
- `GET /api/hotel/{id}`
- `PUT /api/hotel/{id}`

## Required Headers

Every request below needs all three:

```http
X-API-KEY: {your_api_key}
Authorization: Bearer {login_token}
Accept: application/json
Content-Type: application/json
```

Notes:

- `X-API-KEY` is checked by the `api.key` middleware against the server's configured `API_KEY`; a missing/wrong key returns HTTP `401`. The check is skipped only when no key is configured **and** the server runs in a `local` or `testing` environment — anywhere else, an unset key rejects every request.
- `Authorization: Bearer {login_token}` is required because every hotel route is inside the `auth:sanctum` middleware group. Get this token from `POST /api/login`.
- Without a valid bearer token, the API returns HTTP `401 Unauthenticated.` before controller/policy logic ever runs.

## Who Can Call These Endpoints

Every action is gated by `App\Policies\HotelPolicy`.

| Action | Rule |
| --- | --- |
| `index` (list) | Allowed for an `admin`, and for an `employee` whose staff role grants `hotels.view`. Only the hotels they can reach and that aren't suspended. |
| `show` | The user must be an `admin` who can reach the hotel: the account owner for every hotel of the account, and any other admin for their home hotel and the hotels they are a member of. |
| `update` | Same as `show`. |

Practical implications for the UI:

- **`index` lists the hotels a user works in**, so a multi-hotel user can choose where to work with `X-Hotel-Id`. It always lists all of them, whichever hotel is chosen, and ignores a stale `X-Hotel-Id`. An admin gets the full hotel object. An employee gets a short record, and it doesn't open `show` or `update` for them.
- **`show` and `update` reach every hotel the admin can reach, whichever one is chosen.** They don't need `X-Hotel-Id`. Any admin of a hotel can edit its settings, not one particular admin.
- **A suspended hotel is refused.** It leaves the list, and `show`/`update` return the [suspended `403`](auth-api-documentation.md#suspended-account-or-hotel) to whoever would otherwise pass. Anyone else gets the normal `403`, with no `reason`, and is never told it is suspended.
- `show`/`update` for a regular admin: a `403` on a hotel from their own list should not normally happen; a `403` on any other hotel id means "not yours" — treat it like a 404.
- A super admin browses and edits hotels through [`/api/superadmin/hotels`](superadmin-accounts-api-documentation.md); their own token gets `403` here.
- **A soft-deleted hotel can't be reached by its staff.** It drops out of what a user can reach, by default or with `X-Hotel-Id`. Links and tokens are kept, so access returns if the hotel is restored.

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
- `body`: the actual payload (a hotel object, a paginated list, or `null`).

**Validation errors (`422`) are the one exception** — they use Laravel's default shape, not the `message/code/body` wrapper (see [Validation Errors](#validation-errors)).

## The Hotel Object

```json
{
  "id": "019f9b37-c265-726d-a6fe-f7eaa7852636",
  "hotel_group_id": "019f9b37-c260-7abc-9000-1234567890ab",
  "name": "Grand Harbor Hotel",
  "slug": "grand-harbor-hotel",
  "timezone": "Africa/Cairo",
  "currency": "USD",
  "country_code": "EG",
  "city": "Alexandria",
  "address": "12 Corniche Road",
  "whatsapp_number": "201000000001",
  "email": "reservations@grandharbor.test",
  "phone": "+201000000001",
  "is_active": true,
  "housekeeping_team_id": "uuid",
  "cleaning_task_category_id": "uuid",
  "inspection_task_category_id": "uuid",
  "maintenance_team_id": "uuid",
  "maintenance_task_category_id": "uuid",
  "inspection_required": false,
  "created_at": "2026-07-25T21:39:10.000000Z",
  "updated_at": "2026-07-25T21:39:10.000000Z",
  "deleted_at": null
}
```

Field notes for the UI:

- **Settings moved (spec 039, 2026-12-09).** `branding`, `ai_preferences` and
  `proactive_settings` are no longer returned here. The hotel's settings are read and changed
  in [settings-api-documentation.md](settings-api-documentation.md). `currency`, `timezone`,
  the operational defaults, `inspection_required` and `guest_memories_enabled` are still
  returned here, but **changed only through the settings sections**. The notes below describe
  what they mean.

- `id` and `hotel_group_id` are UUID strings, not integers. `hotel_group_id` is the account the hotel belongs to.
- **There is no `owner_id` or `owner`** (*removed 2026-11-07*). A hotel belongs to its account, and the account has at most one owner: the user whose `group_role` is `owner`.
- `email` is only validated as a plain string (max length), not with an email-format rule. Validate format client-side.
- `phone` and `whatsapp_number` are saved with their country code (`+20221234567`), completed with the hotel's own `country_code`, or its account's; `422` when they cannot be. `phone` may also be a 3 to 6 digit hotline, saved as typed. See [Phone numbers](guest-api-documentation.md#phone-numbers).
- `currency` and `currencies` are real ISO 4217 codes; see [Currencies](#currencies). `country_code` is capped at 2 characters and not validated against a list.
- `is_active` defaults to `true` at the database level when omitted on create.
- **Operational defaults** (*2026-09-24, completed 2026-10-04*): where automatic
  housekeeping and maintenance tasks go.
  - `housekeeping_team_id`, `cleaning_task_category_id`, `inspection_task_category_id`:
    cleaning and inspection tasks (check-out, stay-over, re-clean, return to service).
  - `maintenance_team_id`, `maintenance_task_category_id`: maintenance tasks from room
    issues.
  - **Every hotel gets them on creation**: a *Housekeeping* team with *Cleaning* and
    *Inspection* categories and a *Maintenance* team with a *Maintenance* category (an
    existing team of that name is reused). Existing hotels were given them once. Admins can
    rename or replace them; a setting left `null`, or a team made inactive, means the
    automatic task is created unassigned and the admins are emailed once a day. See
    [task-management-api-documentation.md](task-management-api-documentation.md#4-housekeeping-and-maintenance).
- `inspection_required` (*added 2026-10-04*, default `false`): when `true`, a completed
  clean creates an inspection task and a room counts as ready only once inspected. Rooms
  cleaned before it was turned on still count as ready.
- `sales_enabled` (read-only, spec 049; was `transactions_enabled`): whether
  [sales](sales-api-documentation.md#switched-off-by-default) are on. It is a platform setting
  (`FEATURE_SALES`, off by default), the same for every hotel; sending it has no effect. The
  frontend hides Sales and every payment label while it is false.
- `guest_memories_enabled` (*added 2026-10-10*, SPEC-084, default `true`): whether the
  hotel keeps [guest memories](guest-memories-api-documentation.md) — short notes about
  returning guests extracted after check-out — and whether the Concierge uses them. Turning it
  off stops new extraction and the Concierge's use; existing memories stay until deleted.
  Admin-only, like every hotel setting; a change is recorded as `hotel.guest_memories_toggled`.
- `proactive_settings` (*added 2026-10-10*, SPEC-073): whether the WhatsApp Concierge may
  message guests first, and when. Always returned in full, with every unset value at its
  default; **off by default**. All times are hotel-local `H:i`.
  - `triggers`: `first_morning` (the morning after check-in), `mid_stay` (the middle day of
    a stay of 4+ nights), `upcoming_activity` (a reminder of a confirmed booking),
    `recommendation_approved` (an offer as soon as a recommendation is approved for an
    in-house guest who has not been pitched yet).
  - `quiet_hours`: nothing is sent in this window; a message due then waits until it ends.
  - `daily_cap` (1–3): proactive messages per guest per hotel-local day.
  - `milestone_time`: when milestone messages are due.
  - `reminder`: activities starting before `morning_cutoff` are reminded the evening
    before at `evening_before_at`; later ones `hours_before` hours ahead.
  - Messages only go inside WhatsApp's 24-hour window — never as templates or email. See
    [proactive-messages-api-documentation.md](proactive-messages-api-documentation.md).
- Hotels use `SoftDeletes`: a super admin's delete does **not** permanently erase the row, and creating a hotel with the same `slug` in the same account restores it.
- No relations are eager-loaded on this object.
- `setup` (spec 033) is the setup wizard's state: `{ "status": "not_completed" | "completed", "preset", "reminder_dismissed", "applied_at" }`. It is present on `GET /api/hotel/{id}` (and on the hotel in register, login and `GET /api/user`), **not** in the `GET /api/hotel` list. See [hotel-setup-api-documentation.md](hotel-setup-api-documentation.md).

## Currencies

*Added 2026-12-27 (spec 052).* A hotel works in `currency` and may take money in others, set in
[General settings](settings-api-documentation.md). Both hotel bodies, the employee's short one
included, carry them together, the hotel's own first:

```json
"currency": "EGP", "currencies": ["EGP", "USD"]
```

A form offers a choice only when `currencies` has more than one. `GET /api/currencies` (API key
only) returns every code there is: `["AED", "AFN", …]`.

A new record may only use one of the hotel's `currencies`: otherwise `422` on `currency`, "GBP is not
one of this hotel's currencies. Add it in Settings." A record keeps, and may still be edited and paid
in, the currency it already has. Nothing is ever converted.

## 1. List Hotels

Needs `hotels.view`: admins hold it automatically, and employees only through a staff role. See [Who Can Call These Endpoints](#who-can-call-these-endpoints).

### Endpoint

`GET /api/hotel`

### Query Parameters

All optional:

| Param | Type | Example | Behavior |
| --- | --- | --- | --- |
| `filter[<column>]` | string, or array for multiple values | `filter[is_active]=1` | Exact match on any real `hotels` column. |
| `search` | string | `search=Harbor` | Partial (`LIKE %term%`) match across the hotel's string columns (`name`, `slug`, `city`, `email`, etc). |
| `sort` | string | `sort=-created_at` | Sort by a real column. Prefix with `-` for descending. |
| `page` | integer | `page=2` | Page number, 1-indexed. |
| `per_page` | integer, 1–100 | `per_page=25` | Page size. Defaults to 15. |

`filter`/`sort` are validated against the hotels table's real columns; an unknown key returns a `422`.

For an employee, `filter` and `sort` accept only `id`, `name`, `slug`, `timezone`, `currency` and `city`, and `search` reads only `name`, `slug` and `city`.

### Success Response

HTTP `200 OK`. `body` is a Laravel paginator object; `body.data` contains the hotels the caller can reach and that aren't suspended, each shaped as the [hotel object](#the-hotel-object). An employee gets a short record instead:

```json
{ "id": "…", "name": "Grand Harbor Hotel", "slug": "grand-harbor", "timezone": "UTC", "currency": "USD", "city": "Cairo" }
```

### Error: Without `hotels.view`

HTTP `403`, Laravel's default authorization-failure shape (not the custom wrapper):

```json
{ "message": "This action is unauthorized." }
```

## 2. Get a Single Hotel

### Endpoint

`GET /api/hotel/{id}`

### Success Response

HTTP `200 OK`. `body` is a [hotel object](#the-hotel-object), including its `setup` state (spec 033).

### Error: Not Found

HTTP `404` if the id doesn't exist at all:

```json
{ "message": "No query results for model [App\\Models\\Hotel] {id}" }
```

### Error: Not Yours

HTTP `403` if the hotel exists but the caller can't reach it, or is an employee — Laravel's default authorization-failure shape:

```json
{ "message": "This action is unauthorized." }
```

Treat this the same as a 404 in the UI for a regular admin.

## 3. Update a Hotel

### Endpoint

`PUT /api/hotel/{id}` (or `PATCH`, same behavior)

### Request Body

Send only the fields you want to change — every field is optional on update:

```json
{
  "name": "Grand Harbor Hotel & Spa",
  "is_active": false
}
```

### Validation Rules

**Settings are refused here** (spec 039, *2026-12-09*): sending any of `branding`, `currency`,
`accepted_currencies`,
`timezone`, `ai_preferences`, `proactive_settings`, `guest_memories_enabled`,
`inspection_required` or the five operational default ids answers `422`, one error per field
naming its settings section (for example `"proactive_settings has moved to the AI concierge
settings."`). Use `PATCH /api/settings/hotel/{section}` instead. The rules described below
for those fields still apply there.

Same field-level rules as [create](#validation-rules), except every field is optional (`sometimes` instead of `required`), and `slug` uniqueness ignores the hotel's own current row (so re-saving the same slug doesn't trip the unique check).

**Operational defaults.** The five team and category settings (uuid or `null`) must be
this hotel's own — another hotel's gives `403` "The selected teams does not belong to
you." (or `taskCategories`). Each team must be active (`422` "The housekeeping team must
be active." / "The maintenance team must be active."). The cleaning and inspection
categories must belong to the housekeeping team, the maintenance category to the
maintenance team (`422` "The cleaning task category must belong to the housekeeping
team.", and likewise). Choosing another housekeeping or maintenance team without sending
its inspection or maintenance category clears the one left in the old team; the cleaning
category must be sent with a new housekeeping team. On create these five fields are
ignored — the defaults are created with the hotel.

**`inspection_required`** (boolean) is admin-only like every hotel setting.

**`proactive_settings`** (object, admin-only, *2026-10-10*). Send only what changes; it is
merged over the stored settings, e.g. `{"proactive_settings": {"enabled": true}}` or
`{"proactive_settings": {"quiet_hours": {"start": "22:30"}}}`. `422` with the first error
for a bad time (`H:i`), `daily_cap` outside 1–3, `reminder.hours_before` outside 1–24, or an
unknown key (`Unknown proactive setting [send_at_midnight].`).

**`hotel_group_id` is ignored**, for every caller, and so is a stray `owner_id`. Moving a hotel to another account goes through [`PUT /api/superadmin/hotels/{hotel}`](superadmin-accounts-api-documentation.md). Ownership belongs to the account, and a super admin assigns it through the user endpoints.

**Team and category settings are checked against the hotel being edited**, whichever hotel the request otherwise works in.

**`slug`** is unique across every hotel, including soft-deleted ones: a slug a deleted hotel still holds returns `422`.

### Success Response

HTTP `200 OK`. `body` is the updated [hotel object](#the-hotel-object).

### Error: Not Found / Not Yours

Same as [show](#2-get-a-single-hotel): `404` if the id doesn't exist, `403` if the caller can't reach it or is an employee.

### While Impersonating

Every update made on the hotel side records one `hotel.updated` event with each changed field's `from` and `to` *(since 2026-12-25)*, read in the [activity log](event-log-api-documentation.md). In a super admin's [impersonation session](superadmin-impersonation-api-documentation.md) it names the super admin.

## Validation Errors

For any field-shape validation failure (missing required field, wrong type, failed `exists`/`unique` check), Laravel returns its default shape — **not** the custom `message/code/body` wrapper:

```json
{
  "message": "The given data was invalid.",
  "errors": {
    "field_name": ["Human-readable error message."]
  }
}
```

Always check for an `errors` key to distinguish this from the custom-wrapper business-rule errors documented above, which can also carry a `422` or `403` status without that key.

## Example cURL Requests

### List

```bash
curl -X GET "http://your-domain.com/api/hotel?search=Harbor&sort=-created_at&per_page=20" \
  -H "Accept: application/json" \
  -H "X-API-KEY: YOUR_API_KEY" \
  -H "Authorization: Bearer USER_LOGIN_TOKEN"
```

### Update (an admin who can reach the hotel)

```bash
curl -X PUT http://your-domain.com/api/hotel/019f9b37-c265-726d-a6fe-f7eaa7852636 \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "X-API-KEY: YOUR_API_KEY" \
  -H "Authorization: Bearer USER_LOGIN_TOKEN" \
  -d '{ "is_active": false }'
```

## Summary for the Frontend

- Most hotels are created via `/api/register`, not this resource. Build a "manage my hotel" screen (`show`/`update` on the admin's own hotel) for regular admins. Super admin creation and deletion use `/api/superadmin`.
- Every request needs `X-API-KEY` and `Authorization: Bearer {login_token}`.
- `index` lists every hotel the user can reach; `show`/`update` work for any admin who can reach the hotel.
- List with `GET /api/hotel`, filter with `filter[column]=value`, free-text search with `search=`, sort with `sort=column`/`sort=-column`, paginate with `page`/`per_page`.
- `hotel_group_id` is ignored on update, so leave it out of edit forms. There is no `owner_id` any more, and `filter[owner_id]` or `sort=owner_id` return `422`.
- `email`, `currency`, `country_code` are only length/type validated server-side — enforce format client-side.
- `POST` and `DELETE` on these addresses return `405`.
