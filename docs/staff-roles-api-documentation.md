# Staff Roles API Documentation

> **Language (spec 053):** `message` and `errors` follow the `X-Locale` header; codes and data never change. See [localization.md](localization.md).

A **staff role** is a named set of permissions an admin creates for their hotel (for example "Front Desk" or "Housekeeping") and assigns to employees. It controls what each employee can view, create, update and delete.

Defined by `App\Http\Controllers\Core\StaffRoleController` and `App\Http\Controllers\Core\PermissionController`, gated by `App\Policies\StaffRolePolicy`. The permission list is `App\Enums\Permission`.

## How Permissions Work

| User | What they can do |
| --- | --- |
| `super_admin` | Nothing on the hotel routes: their own token gets `403` there (spec 028). They work in `/api/superadmin`, and reach a hotel by impersonating one of its users. |
| `admin` | Everything in their own hotel. Admins never have a staff role. |
| `employee` with no staff role | The [default permissions](#default-permissions), which match what every employee could do before staff roles existed. |
| `employee` with a staff role | **Exactly** the role's permissions. The role replaces the defaults rather than adding to them, so a role without `guests.view` removes guest access. |

Rules that apply whatever a role grants:

- **Own hotel only.** A permission covers records in the employee's own hotel. Another hotel's record still returns `403`, including a hotel they are a member of. Admins are different: they work in any hotel they can reach, one per request, chosen with `X-Hotel-Id` (see [auth-api-documentation.md](auth-api-documentation.md#choosing-a-hotel-x-hotel-id)).
- **Admin-only areas.** These are not in the permission list and cannot be granted:
  - User management (`/api/users`). Within it, only the account owner can create, promote, edit or delete another admin
  - Staff roles and `/api/permissions`
  - Hotel settings (`/api/hotel`). The exception is `hotels.view`, which lists the employee's own hotels as a short record with no settings
  - AI advisor chat (`/api/ai-advisor/chat`)
  - AI credits (`/api/credits`, its history and usage) and buying top-ups (owner only)
  - Payments (`/api/subscription/payments`, paying an order): admins who reach every hotel of the account see them; only the owner pays (spec 036)
- **Hard limits.** Nobody can delete a booking or edit or delete a sale; they are cancelled or voided instead. A live booking's date, time, party and notes can be corrected (`bookings.update`). Only a super admin can create or delete a hotel.

- **Setup presets (spec 033).** The setup wizard can create ready-made staff roles (Front Desk, Housekeeper, Maintenance Technician, Supervisor, Guest Experience) from the existing permissions above. It adds no permission: applying a preset is for the account owner only, because it creates roles. The roles are ordinary staff roles afterwards. See [hotel-setup-api-documentation.md](hotel-setup-api-documentation.md).

### Default Permissions

An employee with no staff role has:

`activities.view`, `availability.view`, `bookings.view`, `bookings.create`, `bookings.update`, `bookings.update_status`, `dashboard.view`, `guests.view`, `recommendations.record_outcome`

`availability.view` was added on purpose: it is read-only, shows staff nothing sensitive, and anyone taking a booking needs it to avoid overselling. `reservations.overbook` is never a default.

`bookings.update` was added on purpose (2026-10-05): the people who take and cancel bookings can also correct a booking's date or party size. That is a smaller act than cancelling, and it is checked against the activity's availability like a new booking. `bookings.override_capacity` (booking past an activity's daily capacity) is never a default.

`reservations.no_show` is never a default either: a no-show releases rooms and records a lost booking, so a hotel grants it on purpose.

`reservations.assign_room` and `reservations.move_room` are never defaults (2026-10-30): they decide where guests sleep and which rooms can be given to others.

`stays.view`, `stays.check_in` and `stays.check_out` are never defaults: the stays lists show guest names, rooms and dates, and check-in/out change room status and occupancy, so a hotel grants them on purpose to its front-desk roles.

`rooms.update_housekeeping_status` and `rooms.set_out_of_order` are never defaults either: both change which rooms can be sold. A housekeeper who should report faults and complete inspections needs `tasks.update`; one who should also be able to take a room off sale when reporting needs `rooms.set_out_of_order`.

None of the five `knowledge_documents.*` permissions is a default, not even `view` (2026-10-07): whatever is uploaded, corrected or switched on is what the guest AI tells guests, so a hotel grants them on purpose. Global knowledge (shared by every hotel) is not a permission at all: it is managed only by super admins under `/api/superadmin` — see the [global knowledge admin API](/D:/Hospitality%20Ecosystem/docs/global-knowledge-admin-api-documentation.md).

None of the six voucher permissions (`reservations.voucher`, `reservations.voucher_email`, `voucher_templates.*`) is a default (2026-10-27): a voucher is a document proving a booking, with guest names and dates, and emailing it sends guest data outside the system.

None of the four export permissions (`reservations.export`, `activities.export`, `bookings.export`, `guests.export`) is a default (2026-11-03), and viewing a list does not allow exporting it: an export takes guest data out of the system in bulk. See [reservations](reservations-api-documentation.md#export-reservations), [activities](activity-api-documentation.md#export-activities), [bookings](booking-entity-documentation.md#export-bookings) and [guests](guest-api-documentation.md#export-guests).

`GET /api/permissions` returns this list as `employee_defaults`, so the UI does not need to hard-code it.

### Permission Reference

| Permission | Endpoints it opens |
| --- | --- |
| `activities.view` | `GET /api/activity`, `GET /api/activity/{id}`, `GET /api/activity/{id}/availability` |
| `activities.create` | `POST /api/activity`, and with `activities.update` `/api/imports` for `kind: activities` (*2026-12-30*) |
| `activities.update` | `PUT /api/activity/{id}`, and with `activities.create` `/api/imports` for `kind: activities` (*2026-12-30*) |
| `activities.delete` | `DELETE /api/activity/{id}` |
| `activities.export` | `GET /api/activity/export` (*added 2026-11-03*; not a default) |
| `activity_categories.view` | `GET /api/activity-category`, `GET /api/activity-category/{id}` |
| `activity_categories.create` | `POST /api/activity-category` |
| `activity_categories.update` | `PUT /api/activity-category/{id}` |
| `activity_categories.delete` | `DELETE /api/activity-category/{id}` |
| `ai_insights.view` | `GET /api/ai-insights` |
| `ai_insights.generate` | `POST /api/ai-insights` |
| `availability.view` | `GET /api/availability` (an employee default) |
| `bookings.view` | `GET /api/booking`, `GET /api/booking/{id}`, `GET /api/booking/cancellation-requests` |
| `bookings.create` | `POST /api/booking` |
| `bookings.update` | `PATCH /api/booking/{id}` (an employee default) |
| `bookings.update_status` | `POST /api/booking/{id}/status`, `POST /api/booking/{id}/cancellation-request/approve`, `POST /api/booking/{id}/cancellation-request/decline` |
| `bookings.override_capacity` | `capacity_override: true` on `POST /api/booking` and `PATCH /api/booking/{id}` (never a default) |
| `bookings.export` | `GET /api/booking/export` (*added 2026-11-03*; not a default) |
| `conversations.view` | `GET /api/conversations`, `GET /api/conversations/{id}` (*added 2026-10-10*; never an employee default — guest conversations are protected guest data) |
| `dashboard.view` | `GET /api/dashboard` (`received_today` also needs `sales.view`) |
| `guests.view` | `GET /api/guest`, `GET /api/guest/{id}` |
| `guests.create` | `POST /api/guest` |
| `guests.update` | `PUT /api/guest/{id}`, `PUT /api/guest/{id}/contact-preference` |
| `guests.delete` | `DELETE /api/guest/{id}` |
| `guests.export` | `GET /api/guest/export` (*added 2026-11-03*; not a default) |
| `guest_memories.view` | `GET /api/guest/{id}/memories` (*added 2026-10-10*; never an employee default) |
| `guest_memories.delete` | `DELETE /api/guest/{id}/memories/{memory}` (*added 2026-10-10*; never an employee default) |
| `history.view` | `GET /api/history/{type}/{id}`. It does not open the [activity log](event-log-api-documentation.md), which is admin-only |
| `hotels.view` | `GET /api/hotel`: the employee's own non-suspended hotels, as a short record. Not an employee default, and doesn't open `GET` or `PUT /api/hotel/{id}` |
| `hotel_policies.view` | `GET /api/hotel-policy` |
| `hotel_policies.create` | `POST /api/hotel-policy` |
| `hotel_policies.update` | `PUT /api/hotel-policy/{id}` |
| `hotel_policies.delete` | `DELETE /api/hotel-policy/{id}` |
| `knowledge_documents.view` | `GET /api/knowledge-documents`, `GET /api/knowledge-documents/{id}`, `GET /api/knowledge-documents/{id}/download`, `GET /api/knowledge-documents/{id}/text` |
| `knowledge_documents.create` | `POST /api/knowledge-documents` |
| `knowledge_documents.update` | `PUT /api/knowledge-documents/{id}`, `POST /api/knowledge-documents/{id}/file`, `PUT /api/knowledge-documents/{id}/text`, `DELETE /api/knowledge-documents/{id}/text` |
| `knowledge_documents.delete` | `DELETE /api/knowledge-documents/{id}`, `GET /api/knowledge-documents/deleted`, `POST /api/knowledge-documents/{id}/restore` |
| `knowledge_documents.reindex` | `POST /api/knowledge-documents/{id}/reindex` |
| `knowledge_base_articles.view` | `GET /api/knowledge-base-articles`, `GET /api/knowledge-base-articles/{id}` |
| `knowledge_base_articles.create` | `POST /api/knowledge-base-articles` |
| `knowledge_base_articles.update` | `PUT /api/knowledge-base-articles/{id}` |
| `knowledge_base_articles.delete` | `DELETE /api/knowledge-base-articles/{id}` |
| `recommendations.view` | `GET /api/recommendation`, `GET /api/recommendation/{id}`, `GET /api/analytics/conversion` |
| `recommendations.update` | `PUT /api/recommendation/{id}` |
| `recommendations.delete` | `DELETE /api/recommendation/{id}` |
| `recommendations.generate` | `POST /api/reservation/{id}/recommendations` |
| `recommendations.record_outcome` | `POST /api/recommendation/{id}/outcome` |
| `recommendations.approve` | `POST /api/recommendation/{id}/approve`, `POST /api/recommendation/{id}/reject`, `POST /api/recommendations/decide` (*added 2026-10-10*; never an employee default — it decides what the hotel tells guests) |
| `reservations.view` | `GET /api/reservation`, `GET /api/reservation/{id}` |
| `reservations.create` | `POST /api/reservation` |
| `reservations.update` | `PUT /api/reservation/{id}`, and `GET /api/reservation/{id}/activity-bookings/impact?action=cancel` |
| `reservations.delete` | `DELETE /api/reservation/{id}`, and `GET /api/reservation/{id}/activity-bookings/impact?action=delete` |
| `reservations.import` | `POST /api/reservation/import`, `GET /api/reservation/imports`, `GET /api/reservation/imports/{id}`, `GET /api/reservation/imports/{id}/rows`, `GET /api/reservation/imports/{id}/report`, `POST /api/reservation/import-previews`, `GET /api/reservation/import-previews`, `GET /api/reservation/import-previews/{id}`, `POST /api/reservation/import-previews/{id}/confirm`, `DELETE /api/reservation/import-previews/{id}` |
| `reservations.overbook` | `overbook_override: true` on `POST /api/reservation` and `PUT /api/reservation/{id}` (on top of `reservations.create` / `reservations.update`; not a default) |
| `reservations.no_show` | `POST /api/reservation/{id}/no-show`, `POST /api/reservation/{id}/undo-no-show`, `POST /api/stays/{id}/no-show`, `POST /api/stays/{id}/undo-no-show`, `GET /api/reservation/{id}/activity-bookings/impact?action=no_show`, and the Admin AI no-show tool (not a default) |
| `reservations.voucher` | `POST /api/reservation/{id}/voucher` (not a default) |
| `reservations.assign_room` | `PUT /api/reservation/{id}/rooms` (assign, change, remove, upgrade), `GET /api/reservation/unassigned-arrivals`, and setting or changing `rooms[].room_id` on `POST /api/reservation` / `PUT /api/reservation/{id}` (on top of create / update); the Admin AI room tool (*added 2026-10-30*; not a default) |
| `reservations.move_room` | `POST /api/stays/{id}/move-room`, and the Admin AI room move tool (*added 2026-10-30*; not a default) |
| `reservations.voucher_email` | `POST /api/reservation/{id}/voucher/email`, `GET /api/reservation/{id}/voucher/emails` (not a default) |
| `reservations.export` | `GET /api/reservation/export` (*added 2026-11-03*; not a default) |
| `rooms.view` | `GET /api/room`, `GET /api/room/{id}`, `GET /api/housekeeping/board` |
| `rooms.create` | `POST /api/room`, and with `rooms.update` `/api/imports` for `kind: rooms` (*2026-12-30*) |
| `rooms.update` | `PUT /api/room/{id}`, and with `rooms.create` `/api/imports` for `kind: rooms` (*2026-12-30*) |
| `rooms.delete` | `DELETE /api/room/{id}` |
| `rooms.update_housekeeping_status` | `PUT /api/room/{id}/housekeeping-status` (manual correction; not a default) |
| `rooms.set_out_of_order` | `POST /api/room/{id}/out-of-order`, `PATCH /api/room/{id}/out-of-order`, `POST /api/room/{id}/return-to-service`, and taking the room out of order from `POST /api/task/{id}/issues` (not a default) |
| `room_types.view` | `GET /api/room-types`, `GET /api/room-types/{id}` |
| `room_types.create` | `POST /api/room-types` |
| `room_types.update` | `PUT /api/room-types/{id}` |
| `room_types.delete` | `DELETE /api/room-types/{id}` |
| `stays.view` | `GET /api/stays`, `GET /api/stays/{id}`, `GET /api/stays/arrivals`, `GET /api/stays/departures`, `GET /api/stays/in-house` (not a default) |
| `stays.check_in` | `POST /api/stays/{id}/check-in`, `POST /api/reservation/{id}/check-in`, and the deprecated `status: checked_in` on `POST /api/reservation` / `PUT /api/reservation/{id}` (on top of `reservations.create` / `reservations.update`; not a default) |
| `stays.check_out` | `POST /api/stays/{id}/check-out`, `POST /api/reservation/{id}/check-out`, `GET /api/reservation/{id}/activity-bookings/impact?action=check_out`, and the deprecated `status: checked_out` on `PUT /api/reservation/{id}` (on top of `reservations.update`; not a default) |
| `task_categories.view` | `GET /api/task-category`, `GET /api/task-category/{id}` |
| `task_categories.create` | `POST /api/task-category` |
| `task_categories.update` | `PUT /api/task-category/{id}` |
| `task_categories.delete` | `DELETE /api/task-category/{id}` |
| `tasks.view` | `GET /api/task`, `GET /api/task/{id}`, `GET /api/maintenance/tasks` |
| `tasks.create` | `POST /api/task` |
| `tasks.update` | `PUT /api/task/{id}`, `POST /api/task/{id}/inspection`, `POST /api/task/{id}/issues` |
| `tasks.delete` | `DELETE /api/task/{id}` |
| `teams.view` | `GET /api/team`, `GET /api/team/{id}` |
| `teams.create` | `POST /api/team` |
| `teams.update` | `PUT /api/team/{id}`, `POST /api/team/{id}/members` |
| `teams.delete` | `DELETE /api/team/{id}` |
| `sales.view` | `GET /api/sales`, `GET /api/sales/summary`, `GET /api/sales/{id}`, `sale_id` on bookings, and `payments` on a reservation's detail |
| `sales.add` | `POST /api/sales`, `GET /api/sales/stay-options`, `GET /api/sales/import/template`, `/api/imports` for `kind: sales` (*2026-12-30*), and with `bookings.view` `POST /api/booking/{id}/pay`, and with `reservations.view` `POST /api/reservation/{id}/payments` |
| `sales.void` | `POST /api/sales/{id}/void` |
| `voucher_templates.view` | `GET /api/voucher-templates`, `GET /api/voucher-templates/fields`, `GET /api/voucher-templates/{id}`, `GET /api/voucher-templates/{id}/image`, `POST /api/voucher-templates/{id}/preview` (with a real `reservation_id`, also `reservations.voucher`; not a default) |
| `voucher_templates.create` | `POST /api/voucher-templates` (not a default) |
| `voucher_templates.update` | `PUT /api/voucher-templates/{id}`, `PUT /api/voucher-templates/{id}/layout`, `POST /api/voucher-templates/{id}/image` (not a default) |
| `voucher_templates.delete` | `DELETE /api/voucher-templates/{id}` (not a default) |
| `general_settings.view` / `.update` | `GET` / `PATCH /api/settings/hotel/general`, `POST`/`DELETE /api/settings/hotel/general/logo` (*added 2026-12-09*, spec 039; never a default) |
| `operations_settings.view` / `.update` | `GET` / `PATCH /api/settings/hotel/operations`: housekeeping and maintenance defaults, inspection, guest memories (*2026-12-09*; never a default) |
| `ai_concierge_settings.view` / `.update` | `GET` / `PATCH /api/settings/hotel/ai_concierge`: persona, working hours, handoff team, daily message cap, proactive messaging (*2026-12-09*; never a default) |
| `booking_settings.view` / `.update` | `GET` / `PATCH /api/settings/hotel/bookings`: how chat bookings are confirmed, and the guest message channels (*2026-12-22*, spec 048; never a default) |
| `invoice_settings.view` / `.update` | `GET` / `PATCH /api/settings/hotel/invoice`, its logo (*2026-12-09*; never a default) |
| `voucher_settings.view` / `.update` | `GET` / `PATCH /api/settings/hotel/vouchers` (*2026-12-09*; never a default) |
| `notification_settings.view` / `.update` | `GET` / `PATCH /api/settings/hotel/notifications` (*2026-12-09*; never a default) |

### Notices each permission receives (spec 037)

Some permissions also make an employee a recipient of staff notices in the hotels they reach: whoever may act on an event is told about it. Admins hold every permission, so they receive all of these. Full catalogue: [notifications-api-documentation.md](notifications-api-documentation.md).

| Permission | Also receives |
| --- | --- |
| `tasks.update` | `task.ai_created`; `task.overdue` (two hours after the due date) |
| `bookings.update_status` | `booking.cancellation_requested` (a default permission, so role-less employees receive it) |
| `reservations.view` | `reservation.whatsapp_created` |
| `teams.update` | `task.routing_problem` |
| `conversations.view` | `guest.escalated` |
| `guest_memories.delete` | `guest.memory_request` |
| `reservations.voucher_email` | `voucher_email.failed` |
| `knowledge_documents.update` | `knowledge.blocked`, `knowledge.failed` |
| `ai_insights.view` | `insights.ready` |
| `reservations.assign_room` | `summary.arrivals_without_room` |
| `recommendations.view` | `summary.proactive_skipped` |

No new permission was added: who receives a notice follows the permissions above, and each user's email choices are their own (`/api/notification-preferences`).

### Admin AI tools (SPEC-055)

The AI advisor itself stays admin-only, but each of its tools checks, every time it runs, the same permission as the staff endpoint it mirrors. No permission was added for the advisor itself. The full list of tools and the permission each checks is in the [AI Advisor Chat API Documentation](/D:/Hospitality%20Ecosystem/docs/ai-advisor-chat-api-documentation.md#tool-catalog). In short:

| Permission | Advisor tools that check it |
| --- | --- |
| `guests.view` / `.create` / `.update` | guest search and lookup, guest messages / create a guest / update a guest |
| `reservations.view` / `.create` / `.update` | reservation list and lookup / create a reservation / change, cancel |
| `reservations.assign_room` | assign, change or remove rooms, and upgrade when the admin asks; also needed to name a specific room when creating a reservation (*2026-10-30*) |
| `reservations.move_room` | move a guest in the house to another room (*2026-10-30*) |
| `room_types.view`, `rooms.view`, `rooms.create` | room types / rooms and the housekeeping board / add a room |
| `rooms.update_housekeeping_status` | set a room's housekeeping status |
| `rooms.set_out_of_order` | take out of order, update, return to service |
| `availability.view`, `stays.view`, `stays.check_in`, `stays.check_out` | availability / arrivals, departures, in-house / check in / check out |
| `reservations.no_show` | mark or undo a no-show (reservation or room) |
| `tasks.view` / `.create` / `.update`, `task_categories.view` | tasks and maintenance / create a task / update a task, report a room issue / categories |
| `activities.view` / `.create` | activities / add an activity |
| `bookings.view` / `.create` / `.update_status` | bookings / book an activity / change status, answer cancellation requests |
| `knowledge_base_articles.view` / `.create` / `.update` | knowledge search / save an article / correct an article |
| `dashboard.view`, `recommendations.view`, `ai_insights.view` | dashboard and occupancy / conversion / insights reports |
| `recommendations.view` / `.approve` | recommendations awaiting review / approve or reject one named recommendation, after the admin confirms (*2026-10-10*) |

Users, staff roles, hotel settings and AI usage stay admin-only for the advisor too: it can read them, never change them. No advisor tool ever overrides overbooking or capacity, whatever permissions the user holds.

## Base URL and Headers

All endpoints are under `/api` and need:

```http
X-API-KEY: {your_api_key}
Authorization: Bearer {login_token}
Accept: application/json
Content-Type: application/json
```

## Who Can Call These Endpoints

Every endpoint in this document, including `GET /api/permissions`, is for `admin` (own hotel). An employee gets `403` whatever their role grants, and so does a super admin's own token. A super admin lists a hotel's roles through [`GET /api/superadmin/hotels/{hotel}/staff-roles`](superadmin-accounts-api-documentation.md#a-hotels-staff-roles-and-teams) and assigns one through `PUT /api/superadmin/users/{user}/access`; only the hotel's own admins define roles.

### While Impersonating

Every write here (`POST`, `PUT`, `PATCH`, `DELETE`) returns `403` to a super admin's [impersonation token](superadmin-impersonation-api-documentation.md), before the role is looked up. Reads work under the impersonated user's permissions. The permission reference above doesn't change, because this isn't a permission.

## Response Format

Successful responses use the usual wrapper:

```json
{ "message": "Some message", "code": 200, "body": {} }
```

Validation errors (`422`) use Laravel's default shape `{ "message": "...", "errors": { "field": ["..."] } }`. A policy failure is `{ "message": "This action is unauthorized." }` with `403`.

## The Staff Role Object

```json
{
  "id": "019fb2a0-1111-7000-9000-abcdef123456",
  "hotel_id": "019f9b37-c265-726d-a6fe-f7eaa7852636",
  "name": "Front Desk",
  "description": "Check-in, guests and bookings",
  "permissions": ["guests.view", "guests.update", "bookings.view", "bookings.create"],
  "users_count": 3,
  "created_at": "2026-09-15T09:00:00.000000Z",
  "updated_at": "2026-09-15T09:00:00.000000Z"
}
```

- `permissions` is always an array of permission values and may be empty.
- `users_count` is the number of employees who hold the role.

## 1. List Permissions

`GET /api/permissions`

Returns everything a role editor needs: all permissions grouped by resource, plus the defaults for employees without a role. The `label` of a group and of a permission is display text in the request's language (`X-Locale`, spec 053); `group`, `value` and `action` never change. A new permission needs its action and group named in `lang/{en,ar}/labels.php`.

*Changed 2026-12-25 (spec 049):* the `transactions` group no longer exists: a role that held it holds nothing in its place, so grant the new permissions.

HTTP `200`:

```json
{
  "message": "Permissions fetched successfully.",
  "code": 200,
  "body": {
    "groups": [
      {
        "group": "guests",
        "label": "Guests",
        "permissions": [
          { "value": "guests.view", "action": "view", "label": "View" },
          { "value": "guests.create", "action": "create", "label": "Create" },
          { "value": "guests.update", "action": "update", "label": "Update" },
          { "value": "guests.delete", "action": "delete", "label": "Delete" }
        ]
      },
      {
        "group": "bookings",
        "label": "Bookings",
        "permissions": [
          { "value": "bookings.view", "action": "view", "label": "View" },
          { "value": "bookings.create", "action": "create", "label": "Create" },
          { "value": "bookings.update", "action": "update", "label": "Update" },
          { "value": "bookings.update_status", "action": "update_status", "label": "Update Status" },
          { "value": "bookings.override_capacity", "action": "override_capacity", "label": "Override Capacity" }
        ]
      }
    ],
    "employee_defaults": ["activities.view", "availability.view", "bookings.view", "bookings.create", "bookings.update", "bookings.update_status", "dashboard.view", "guests.view", "recommendations.record_outcome"]
  }
}
```

(Shortened: the real response has every group from the [permission reference](#permission-reference).)

Not every group has all four of view/create/update/delete (for example, `sales` has `view`, `add` and `void`). Build the grid from the response rather than assuming a fixed set of columns.

## 2. List Staff Roles

`GET /api/staff-roles`

Supports the usual `filter[<column>]`, `search`, `sort` (`-name` for descending), `page` and `per_page` (1–100, default 15). An admin sees only their own hotel's roles.

HTTP `200`. `body.data` holds [staff role objects](#the-staff-role-object); pagination is under `body.meta` and `body.links`.

## 3. Create a Staff Role

`POST /api/staff-roles`

```json
{
  "name": "Housekeeping",
  "description": "Rooms and tasks",
  "permissions": ["rooms.view", "rooms.update", "tasks.view", "tasks.update"]
}
```

| Field | Rules |
| --- | --- |
| `name` | required, string, max 255, unique among this hotel's roles. Another hotel may use the same name, and so can a new role after the old one is deleted. |
| `description` | optional, string. |
| `permissions` | required but may be empty `[]`; must be a JSON array (not an object) of distinct values from the [permission reference](#permission-reference). An unknown value, for example `users.update`, returns `422`. |
| `hotel_id` | Ignored: the role always goes to the hotel the request works in. |

HTTP `201` with the created staff role.

Errors:

- `422`: validation (duplicate name, unknown or repeated permission, missing `name`).
- `403` `{ "message": "You must belong to a hotel.", "code": 403, "body": null }`: an admin with no hotel.

## 4. Get a Staff Role

`GET /api/staff-roles/{id}`

HTTP `200` with the staff role. `404` if the id doesn't exist; `403` if it belongs to another hotel. Treat the `403` like a `404`.

## 5. Update a Staff Role

`PUT /api/staff-roles/{id}` (or `PATCH`)

Send only what changes. `permissions`, if sent, **replaces** the whole list; it is not merged.

```json
{ "permissions": ["rooms.view", "tasks.view", "tasks.update"] }
```

Same rules as create, but every field is optional. Changes take effect on the employees' next request; they don't need to log in again.

HTTP `200` with the updated role. `403` for another hotel's role.

## 6. Delete a Staff Role

`DELETE /api/staff-roles/{id}`

The role is soft-deleted. You **can't delete a role that is still assigned**. Move its employees to another role, or to no role, first:

HTTP `422`:

```json
{
  "message": "This staff role is still assigned to employees. Reassign them before deleting it.",
  "code": 422,
  "body": null
}
```

Use `users_count` to warn before the admin tries. On success, HTTP `200` with `"Staff role deleted successfully."`.

## Assigning a Role to an Employee

A role is assigned through user management with `staff_role_id`. See [User Management API](/D:/Hospitality%20Ecosystem/docs/user-management-api-documentation.md#staff-roles).

```http
PUT /api/users/{id}
{ "staff_role_id": "019fb2a0-1111-7000-9000-abcdef123456" }
```

- Send `"staff_role_id": null` to put the employee back on the defaults.
- A role from another hotel returns `403`.
- Giving a role to an `admin` or `super_admin` returns `422`.
- Promoting an employee to admin clears their role.

## Showing and Hiding UI

`GET /api/user` (and every user object from `/api/users`) includes `permissions`, the user's **effective** permissions:

- the full list for admins and super admins (a super admin's is reported but used nowhere: their own token never reaches a hotel route),
- the defaults for an employee without a role,
- the role's list otherwise.

Decide what to show from that array (e.g. `permissions.includes('rooms.create')`) instead of checking `role === 'admin'`. The server still enforces every rule, so a hidden button is a convenience, not the protection.

`permissions` never includes the admin-only areas. Keep using `role` for the users, staff roles, hotel settings, AI advisor, usage and billing screens. AI credits and top-ups (spec 035) are not grantable either: admins see the credit screens, and only the owner buys top-ups. Billing (spec 034) and payments (spec 036) are not grantable permissions: the account owner changes the plan and pays, and admins who reach every hotel of the account can view both. `hotels.view` only covers the list of hotels.

## Audit Trail

*(Since 2026-12-25 every staff account change is in the [activity log](event-log-api-documentation.md).)* Creating, updating or deleting a role writes `staff_role.created`, `staff_role.updated` or `staff_role.deleted` to the event log, including the name, description and permission changes. Assigning or removing a user's role writes `user.staff_role_assigned` with the previous and new `staff_role_id`.

## Related Docs

- [User Management API](/D:/Hospitality%20Ecosystem/docs/user-management-api-documentation.md)
- [Latest Changes — 2026-09-15](/D:/Hospitality%20Ecosystem/docs/latest-changes-2026-09-15.md)
