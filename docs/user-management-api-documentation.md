# User Management API Documentation

This document describes the user-management APIs, defined by `App\Http\Controllers\Core\UserController` and gated by `App\Policies\UserPolicy`.

It covers `index`, `store`, `show`, `update`, and `destroy` — full CRUD, unlike some other resources in this app (e.g. Hotel Policy has no `show`).

**Do not confuse this with `GET /api/user` (singular).** That's a completely different, unrelated endpoint — "give me the currently authenticated user" — available to any logged-in user regardless of role. Everything in this document is under `/api/users` (plural) and is admin only.

> **Super admins (spec 028, 2026-11-10):** a super admin's own token gets `403` `Super admins use /api/superadmin.` on every endpoint in this document, before any record is looked up. A super admin manages users through [`/api/superadmin/users`](superadmin-accounts-api-documentation.md#users), including `DELETE /api/superadmin/users/{user}`, and reaches a hotel's screens only through an [impersonation session](superadmin-impersonation-api-documentation.md).

## Base URL

All endpoints below are defined in `routes/api.php`, so they are served under:

`/api`

Examples:

- `GET /api/users`
- `POST /api/users`
- `GET /api/users/{id}`
- `PUT /api/users/{id}`
- `DELETE /api/users/{id}`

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
- `Authorization: Bearer {login_token}` is required because every `/api/users` route is inside the `auth:sanctum` middleware group. Get this token from `POST /api/login`.
- Without a valid bearer token, the API returns HTTP `401 Unauthenticated.` before controller/policy logic ever runs.

## Who Can Call These Endpoints

Every action is gated by `App\Policies\UserPolicy`.

| Action | Rule |
| --- | --- |
| `index` (list) | The user's `role` must be `admin`. Results are scoped to the hotel the request works in (see below). |
| `show` (view one) | The user must be `admin`, the target's `hotel_id` must equal the hotel the request works in, **and** the target must not be a `super_admin`. |
| `store` (create) | The user's `role` must be `admin`, **and** they must have a hotel to work in (see [Create](#2-create-a-user)). Cannot create a `super_admin`. Only the account owner can create an `admin`. |
| `update` / `destroy` | As `show`. Cannot grant the `super_admin` role. Only the account owner can update or delete another `admin`, or promote someone to `admin`, or update or delete an employee who reaches a hotel the acting admin can't. An admin can always view and edit themselves, whichever hotel they work in. Nobody can change an owner's role or delete them here: a super admin does it through [`/api/superadmin/users`](superadmin-accounts-api-documentation.md#users). |

Anyone who is not `admin` (an `employee`, or a super admin's own token) gets HTTP `403` on **every** route in this document, including `index`. A [staff role](/D:/Hospitality%20Ecosystem/docs/staff-roles-api-documentation.md) cannot change this: user management is never grantable to employees.

Practical implications for the UI:

- A non-admin user should never reach this screen; treat a `403` here as "shouldn't be on this page."
- A `403` on `show`/`update`/`destroy` for a specific user id most likely means that user belongs to a different hotel — treat it like a `404`. An owner manages another hotel's staff by choosing that hotel with `X-Hotel-Id`.
- A `403` on `update`/`destroy` of an **employee** you can see means they are a member of a hotel you can't reach; only the owner, or an admin who reaches all their hotels, can change them.
- A `403` on `update`/`destroy` of an **admin** you can see means you aren't the account owner. Hide edit and delete on other admins' rows, and the admin choice in the role field, unless the signed-in user has `group_role: "owner"`.
- An admin's `index` always includes their own user record, even if — for data-consistency reasons unrelated to this endpoint — their own `hotel_id` column happens to be unset (the backend resolves "my hotel" via ownership as a fallback and explicitly OR's in the caller's own id, so this can't silently exclude them).

### While Impersonating

Every write here (`POST`, `PUT`, `PATCH`, `DELETE`) returns `403` to a super admin's [impersonation token](superadmin-impersonation-api-documentation.md), before the user is looked up, so a session can't set a lasting password or change an email or role. Reads work under the impersonated user's permissions.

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
- `body`: the actual payload (a user object, a paginated list, or `null`).

**Validation errors (`422`) are the one exception** — they use Laravel's default shape, not the `message/code/body` wrapper (see [Validation Errors](#validation-errors)).

## The User Object

```json
{
  "id": "019facde-1111-7000-9000-abcdef123456",
  "name": "Youssef Kamal",
  "email": "youssef@example.com",
  "role": "employee",
  "phone_number": "+201234567890",
  "team_id": "019fabcd-1234-7000-9000-123456789abc",
  "hotel_id": "019f9b37-c265-726d-a6fe-f7eaa7852636",
  "hotel_group_id": null,
  "group_role": null,
  "staff_role_id": "019fb2a0-1111-7000-9000-abcdef123456",
  "email_verified_at": null,
  "staff_role": {
    "id": "019fb2a0-1111-7000-9000-abcdef123456",
    "hotel_id": "019f9b37-c265-726d-a6fe-f7eaa7852636",
    "name": "Housekeeping",
    "description": "Rooms and tasks",
    "permissions": ["rooms.view", "rooms.update", "tasks.view", "tasks.update"],
    "created_at": "2026-09-15T09:00:00.000000Z",
    "updated_at": "2026-09-15T09:00:00.000000Z"
  },
  "permissions": ["rooms.view", "rooms.update", "tasks.view", "tasks.update"],
  "team": {
    "id": "019fabcd-1234-7000-9000-123456789abc",
    "hotel_id": "019f9b37-c265-726d-a6fe-f7eaa7852636",
    "name": "Housekeeping",
    "description": "Room cleaning and turndown",
    "is_active": true,
    "created_at": "2026-07-15T09:00:00.000000Z",
    "updated_at": "2026-07-15T09:00:00.000000Z"
  },
  "hotel": {
    "id": "019f9b37-c265-726d-a6fe-f7eaa7852636",
    "hotel_group_id": "019f9b37-0000-7000-9000-000000000001",
    "name": "Grand Harbor Hotel",
    "slug": "grand-harbor-hotel",
    "timezone": "Africa/Cairo",
    "currency": "EGP",
    "country_code": "EG",
    "city": "Alexandria",
    "address": "1 Corniche Road",
    "whatsapp_number": "201000000000",
    "email": "info@grandharbor.example",
    "phone": "+2031234567",
    "branding": null,
    "ai_preferences": null,
    "is_active": true,
    "created_at": "2026-07-01T08:00:00.000000Z",
    "updated_at": "2026-07-01T08:00:00.000000Z"
  },
  "created_at": "2026-08-01T10:00:00.000000Z",
  "updated_at": "2026-08-01T10:00:00.000000Z"
}
```

Field notes for the UI:

- `id`, `hotel_id`, `team_id`, and `hotel_group_id` are UUID strings, not integers. All three foreign keys can be `null`.
- `password` and `remember_token` are **never** included in the response — the body is built by `UserResource`, which doesn't output them.
- `role` is one of `admin`, `employee`, `super_admin`. Defaults to `employee` at the database level if omitted on create.
- `hotel_group_id` and `group_role` describe account (hotel group) membership. `group_role` is `owner` or `null`, and an account has at most one owner, who reaches all its hotels. Neither is written through this endpoint — see [Create](#2-create-a-user). A super admin sets them through the [super admin user endpoints](superadmin-accounts-api-documentation.md#users).
- `hotel`, `team` and `staff_role` are eager-loaded on every response from this controller (`show`, `store`, `update`, and each row in `index`), and on `GET /api/user`. Any of them can be `null` if the matching id is unset.
- `staff_role_id` / `staff_role` are the employee's [staff role](/D:/Hospitality%20Ecosystem/docs/staff-roles-api-documentation.md), `null` when none is assigned. Always `null` for admins.
- `locale_choice` (*added 2026-12-09*, spec 039) is the language the user chose for their notices (`en`, `ar` or `null`). `locale` is the one in effect (their choice, else their home hotel's default) and is returned where `permissions` is. Users change theirs through `PATCH /api/settings/me`, never through this endpoint.
- `permissions` is the user's **effective** permission list: every permission for an admin (and for a super admin, whose list is reported but used nowhere), the role's list for an employee with a role, and the defaults for an employee without one. Use it to show or hide UI.
- `hotel` is the full hotel object (`HotelResource`), not a trimmed summary. Its nested `hotel_group` isn't loaded, so that key is absent. With `X-Hotel-Id`, `hotel` is the chosen hotel while `hotel_id` stays the user's home hotel. `team` is `TeamResource` without its `hotel`, `members`, or `task_categories`.
- Users are **not** soft-deleted — `DELETE` permanently removes the row (see [Delete a User](#5-delete-a-user)).

## 1. List Users

### Endpoint

`GET /api/users`

### Query Parameters

All optional:

| Param | Type | Example | Behavior |
| --- | --- | --- | --- |
| `filter[<column>]` | string, or array for multiple values | `filter[role]=employee` | Exact match on any real `users` column. |
| `search` | string | `search=youssef` | Partial (`LIKE %term%`) match across the user's string/text columns. |
| `sort` | string | `sort=-created_at` | Sort by a real column. Prefix with `-` for descending. |
| `page` | integer | `page=2` | Page number, 1-indexed. |
| `per_page` | integer, 1–100 | `per_page=25` | Page size. Defaults to 15. |

`filter`/`sort` are validated against the `users` table's real columns; an unknown key returns a `422`.

**Scoping:** for a regular admin, the query returns only users whose `hotel_id` matches the admin's own hotel, **plus the admin's own record** (belt-and-suspenders — see [Who Can Call These Endpoints](#who-can-call-these-endpoints)).

### Success Response

HTTP `200 OK`. `body` is a Laravel **API Resource collection** (`UserResource::collection($paginator)`), not a flat paginator. `body.data` holds [user objects](#the-user-object), and pagination lives under `body.meta` and `body.links`, not at the top level of `body`:

```json
{
  "message": "Users fetched successfully.",
  "code": 200,
  "body": {
    "data": [
      { "...": "one or more user objects, see The User Object above" }
    ],
    "links": {
      "first": "http://your-domain.com/api/users?page=1",
      "last": "http://your-domain.com/api/users?page=1",
      "prev": null,
      "next": null
    },
    "meta": {
      "current_page": 1,
      "from": 1,
      "last_page": 1,
      "links": [
        { "url": null, "label": "&laquo; Previous", "page": null, "active": false },
        { "url": "http://your-domain.com/api/users?page=1", "label": "1", "page": 1, "active": true },
        { "url": null, "label": "Next &raquo;", "page": null, "active": false }
      ],
      "path": "http://your-domain.com/api/users",
      "per_page": 15,
      "to": 4,
      "total": 4
    }
  }
}
```

For pagination UI, read `body.meta.current_page`, `body.meta.last_page`, `body.meta.total`, and `body.meta.per_page`, not `body.current_page` and so on.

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

## 2. Create a User

### Endpoint

`POST /api/users`

### Request Body

```json
{
  "name": "Youssef Kamal",
  "email": "youssef@example.com",
  "password": "Password123!",
  "phone_number": "+201234567890",
  "role": "employee",
  "team_id": "019fabcd-1234-7000-9000-123456789abc"
}
```

### Validation Rules

| Field | Rules |
| --- | --- |
| `hotel_id` | **Do not send it** — see below. |
| `name` | required, string, max 255. |
| `email` | required, string, max 255, must be unique across all users. |
| `password` | required, string, max 255. Hashed automatically — **do not** pre-hash it client-side. Unlike `POST /api/register`, there is **no `password_confirmation` field** on this endpoint. |
| `phone_number` | optional, string. Saved with its country code, completed with the user's hotel's country (see [Phone numbers](guest-api-documentation.md#phone-numbers)); `422` when it cannot be. Unique across all users **by its digits**, so `01121212122` is taken when `+201121212122` is. |
| `role` | optional, `admin` or `employee`. Defaults to `employee` if omitted. `admin` is only for the account owner, and `super_admin` is refused for every caller — see below. |
| `hotel_group_id`, `group_role` | Ignored for every caller — see below. |
| `team_id` | optional, must reference an existing team, and that team must belong to the resolved hotel (see below) — otherwise `403`. |
| `staff_role_id` | optional, nullable. Must reference a staff role of the resolved hotel — otherwise `403`. Only for employees — see [Staff Roles](#staff-roles). |

**Important — `hotel_id` is never taken from the request:** whatever you send is discarded and overwritten with the hotel the request works in: the one chosen with `X-Hotel-Id`, or the admin's default hotel. Sending a *real* hotel id that isn't yours is silently ignored (the user is still created under your own hotel) — but sending a hotel id that **doesn't exist at all** fails validation first with a `422` (`hotel_id` is checked against `hotels.id` before the controller ever runs). Simplest correct behavior: don't include `hotel_id` in the request body at all.

A super admin creates users through [the super admin API](superadmin-accounts-api-documentation.md), where the new user sets their own password.

**Important — the calling admin must have an associated hotel:** if the logged-in admin has no hotel, the request is rejected before any user is created (see [Error: No Associated Hotel](#error-no-associated-hotel)).

**Important — `team_id` must belong to the same hotel:** if you send `team_id`, the backend checks it against the hotel the user is being created under (the admin's own hotel). A team from a different hotel returns `403`.

**Important — nobody can assign the `super_admin` role:** sending `role: "super_admin"` (on create or update) returns `403` with the message `The super admin role cannot be assigned through the API.` for every caller, and nothing is written. Don't offer "Super admin" in any role picker. Super admins come only from the seeder.

**Important — account membership isn't written here** (*changed 2026-11-07*): `hotel_group_id` and `group_role` decide which hotels a user can reach. Sent by anyone, they are silently dropped, the same way `hotel_id` is; the rest of the request still succeeds. A malformed `group_role` still gets `422`. Account membership goes through the [super admin user endpoints](superadmin-accounts-api-documentation.md#users). Super admins have no hotel or account links, so sending either for a super admin target returns `403` with the message `A super admin cannot be linked to a hotel or account.`

**Important — only the account owner manages admins** (*2026-11-07*): an admin who isn't the owner gets `403` with `Only the account owner can create or promote an admin.` for `role: "admin"` on create, or as a change on update, and `403` for any update or delete of another admin. Re-sending a user's existing role isn't a change. The owner can edit their own details, but changing their own role returns `403` with `An account owner's role can only be changed by a super admin.`, and deleting themselves returns `403`. An admin who isn't the owner also gets `403` for an update or delete of an employee who is a member of a hotel the admin can't reach, since resetting their password would let the admin sign in there. An owner's role is changed through `PUT /api/superadmin/users/{user}/access`, and an owner is deleted through `DELETE /api/superadmin/users/{user}` once that role is cleared.

### Staff Roles

`staff_role_id` decides what an employee may do (see [Staff Roles API](/D:/Hospitality%20Ecosystem/docs/staff-roles-api-documentation.md)). It is accepted on create and update:

- **Employees only.** Sending a non-null `staff_role_id` for a user whose role is (or is being set to) `admin` or `super_admin` returns `422` `{ "message": "Only employees can be given a staff role.", "code": 422, "body": null }`.
- **Same hotel.** A role from another hotel, or any role when there is no hotel context, returns `403` `{ "message": "The selected staff role does not belong to you.", "code": 403, "body": null }`.
- **`null` means the defaults.** An employee with no role gets the default employee permissions.
- **Promotion clears it.** Updating an employee's `role` to `admin` sets `staff_role_id` to `null` automatically.
- **Audited.** A change of role alone is written to the event log as `user.staff_role_assigned`; with other changes it is a field of `user.created` or `user.updated`. Creating, editing and deleting users, and password changes, are in the [activity log](event-log-api-documentation.md) *(since 2026-12-25)*; a password is named, never stored.

### Success Response

HTTP `201 Created`. `body` is the created [user object](#the-user-object).

### Error: Missing/Invalid Fields

HTTP `422`:

```json
{
  "message": "The given data was invalid.",
  "errors": {
    "email": ["The email has already been taken."],
    "password": ["The password field is required."]
  }
}
```

### Error: No Associated Hotel

Custom `message/code/body` wrapper, not the validation shape:

HTTP `403`:

```json
{
  "message": "User does not have an associated hotel.",
  "code": 403,
  "body": null
}
```

### Error: Team Belongs to a Different Hotel (or No Hotel Context)

HTTP `403`:

```json
{
  "message": "The selected team does not belong to you.",
  "code": 403,
  "body": null
}
```

### Error: Non-Admin

HTTP `403`, Laravel's default authorization-failure shape:

```json
{ "message": "This action is unauthorized." }
```

## 3. Get a User

### Endpoint

`GET /api/users/{id}`

### Success Response

HTTP `200 OK`. `body` is the [user object](#the-user-object).

### Error: Not Found

HTTP `404` if the id doesn't exist:

```json
{ "message": "No query results for model [App\\Models\\User] {id}" }
```

### Error: Belongs to a Different Hotel

HTTP `403` for a regular admin whose own hotel doesn't match the target user's hotel — Laravel's default authorization-failure shape:

```json
{ "message": "This action is unauthorized." }
```

Treat this the same as a `404` in the UI.

**Admins without a hotel:** an admin whose own `hotel_id` is unset manages nobody through `show`/`update`/`destroy` — not even their own record — and gets `403`. (Before 2026-09-13 two hotel-less users "matched" each other, which let such an admin edit super admins.) Use `GET /api/user` for the caller's own profile. A super admin target always returns `403` to a regular admin, even one attached to the same hotel.

## 4. Update a User

### Endpoint

`PUT /api/users/{id}` (or `PATCH`, same behavior)

### Request Body

Send only the fields you want to change:

```json
{
  "name": "Youssef Kamal (Updated)",
  "team_id": "019fabcd-1234-7000-9000-123456789abc"
}
```

### Validation Rules

Same field-level rules as [create](#validation-rules), except every field is optional, and uniqueness checks (`email`, `phone_number`) ignore the record being updated.

**`hotel_id` can never be changed through this endpoint, for anyone.** It is always forced server-side back to the user's existing `hotel_id` before saving. Sending a different `hotel_id` has no effect and produces no error — the request just succeeds as if you hadn't sent it. Simplest correct behavior: don't include `hotel_id` in the request body.

**`team_id` is re-validated against the target user's own hotel on every update**, the same way as on create — a team from a different hotel returns `403`. This check runs even if you don't touch `team_id` in this request, using the user's *current* `team_id`; in practice this only matters if the user's hotel and team have somehow drifted out of sync already.

### Success Response

HTTP `200 OK`. `body` is the updated [user object](#the-user-object).

### Error: Not Found / Wrong Hotel / Invalid Team

Same shapes as [create](#error-missinginvalid-fields) and [show](#error-belongs-to-a-different-hotel): `404` if the id doesn't exist, `403` (unauthorized shape) if the target belongs to a different hotel, `403` (`message/code/body` wrapper, "The selected team does not belong to you.") if `team_id` doesn't resolve to the user's own hotel.

## 5. Delete a User

### Endpoint

`DELETE /api/users/{id}`

This is a **hard delete** — the row is permanently removed, unlike e.g. Hotel Policy or Guest which soft-delete.

### Success Response

HTTP `200 OK`:

```json
{
  "message": "User deleted successfully.",
  "code": 200,
  "body": null
}
```

### Error: Not Found / Wrong Hotel

Same as [update](#4-update-a-user): `404` if the id doesn't exist, `403` if it belongs to a different hotel.

## 6. Reset a User's Two-Factor Login

*Added 2026-12-09, spec 039.* For a user who lost their authenticator app and recovery codes.

```
DELETE /api/users/{id}/two-factor
```

- Allowed to whoever may [update](#4-update-a-user) the user: an admin for employees, the account owner alone for admins (`403` otherwise).
- Refused during a support session.
- Refused (`403`) for the caller's own account: they turn their own off with `DELETE /api/user/two-factor` and their password.
- The user's two-factor login is turned off, the reset is recorded as `user.two_factor_reset`, and the user is told (`account.two_factor_reset`, inbox and email).
- When the owner requires two-factor for admins and the user is one, their open sessions become enrol-only at once.
- They set it up again from their security settings ([settings-api-documentation.md](settings-api-documentation.md#security)).

`200 OK` with `{ "message": "Two-factor login was reset.", "code": 200, "body": null }`.

## Validation Errors

For any field-shape validation failure (missing required field, wrong type, duplicate unique value), Laravel returns its default shape — **not** the custom `message/code/body` wrapper:

```json
{
  "message": "The given data was invalid.",
  "errors": {
    "field_name": ["Human-readable error message."]
  }
}
```

The UI should distinguish this from the custom-wrapper business-rule errors (`"User does not have an associated hotel."`, `"The selected team does not belong to you."`), which have no `errors` key.

## Example cURL Requests

### List

```bash
curl -X GET "http://your-domain.com/api/users?search=youssef&sort=-created_at" \
  -H "Accept: application/json" \
  -H "X-API-KEY: YOUR_API_KEY" \
  -H "Authorization: Bearer USER_LOGIN_TOKEN"
```

### Create

```bash
curl -X POST http://your-domain.com/api/users \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "X-API-KEY: YOUR_API_KEY" \
  -H "Authorization: Bearer USER_LOGIN_TOKEN" \
  -d '{
    "name": "Youssef Kamal",
    "email": "youssef@example.com",
    "password": "Password123!",
    "role": "employee"
  }'
```

### Get

```bash
curl -X GET http://your-domain.com/api/users/019facde-1111-7000-9000-abcdef123456 \
  -H "Accept: application/json" \
  -H "X-API-KEY: YOUR_API_KEY" \
  -H "Authorization: Bearer USER_LOGIN_TOKEN"
```

### Update (partial)

```bash
curl -X PUT http://your-domain.com/api/users/019facde-1111-7000-9000-abcdef123456 \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "X-API-KEY: YOUR_API_KEY" \
  -H "Authorization: Bearer USER_LOGIN_TOKEN" \
  -d '{ "name": "Youssef Kamal (Updated)" }'
```

### Delete

```bash
curl -X DELETE http://your-domain.com/api/users/019facde-1111-7000-9000-abcdef123456 \
  -H "Accept: application/json" \
  -H "X-API-KEY: YOUR_API_KEY" \
  -H "Authorization: Bearer USER_LOGIN_TOKEN"
```

## Summary for the Frontend

- `/api/users` (plural, this document) is the admin user-management CRUD. `/api/user` (singular) is an unrelated "who am I" endpoint open to any authenticated user — don't conflate the two in routing/permissions logic.
- Employees (any non-admin) and a super admin's own token get `403` on every route here — treat as "not your page," don't render this UI for them at all.
- `index` scoping differs by role: an admin sees only the users of the hotel the request works in (plus themselves, always).
- `index`'s pagination metadata is nested under `body.meta` (`current_page`, `last_page`, `total`, `per_page`), not flat on `body`.
- Every user object carries both the `hotel_id`/`team_id` scalars and the nested `hotel`/`team` objects (either can be `null`).
- Never send `hotel_id` on **update** — it's always forced server-side and any value you send is silently ignored.
- On **create**, `hotel_id` is never used: the user goes to the hotel the request works in.
- `team_id` (create and update) must belong to the same hotel the user is/will be in, or you get a `403` with a dedicated message — surface it as a form-level error near the team picker.
- Nobody can grant `super_admin` through the API; every caller gets `403`. Only the account owner can create or promote an `admin`, or edit or delete another admin. `hotel_group_id` / `group_role` are always ignored.
- There is no `password_confirmation` field on this endpoint (unlike `/api/register`) — if your form has a "confirm password" field, only send `password` to the API.
- `DELETE` is a **hard delete** here — no `deleted_at`, no undo. Confirm destructively in the UI.
- Show a staff role picker only for employees (`staff_role_id`, same hotel, `null` = defaults). Drive the rest of the app's UI from each user's `permissions` array rather than from `role`.
- A `403` on `show`/`update`/`destroy` for a specific id should be treated like a `404` (wrong hotel, a super admin, or a caller with no hotel — see [the note](#error-belongs-to-a-different-hotel)).

## Related Docs

- [Auth API Documentation](/D:/Hospitality%20Ecosystem/docs/auth-api-documentation.md)
- [Hotel API Documentation](/D:/Hospitality%20Ecosystem/docs/hotel-api-documentation.md)
- [Super Admin Accounts API Documentation](/D:/Hospitality%20Ecosystem/docs/superadmin-accounts-api-documentation.md)
- [Hotel Policy API Documentation](/D:/Hospitality%20Ecosystem/docs/hotel-policy-api-documentation.md)
- [Task Management API Documentation](/D:/Hospitality%20Ecosystem/docs/task-management-api-documentation.md)
- Companion Postman collection: `docs/postman/user-management-api.postman_collection.json`
