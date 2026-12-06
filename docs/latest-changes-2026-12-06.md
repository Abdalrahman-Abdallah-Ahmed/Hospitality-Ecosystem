# Latest changes — 2026-12-06

## Staff notifications (spec 037)

Every staff notice now reaches the users who hold the permission to act on it, appears in the in-app inbox as well as by email, and each user chooses which notices also email them. Sixteen new notices were added. Details and the full list: [notifications-api-documentation.md](notifications-api-documentation.md).

### Breaking: inbox items moved `title`, `body` out of `data`, and gained `kind`, `hotel_id`, `link`

```json
{ "id": "…", "type": "billing.grace_started", "kind": "billing.standing", "title": "…", "body": "…",
  "hotel_id": null, "link": null, "data": { "account_id": "…" }, "read_at": null, "created_at": "…" }
```

`data` no longer repeats `title` and `body`. Read them from the item. `type` is unchanged, and `kind` groups types: billing notices keep their detailed `type`.

### Breaking: notices go to permission holders, not to admins

`task.ai_created`, `booking.cancellation_requested`, `reservation.whatsapp_created` and `task.routing_problem` used to email the hotel's admins only. They now go to every user holding the matching permission (`tasks.update`, `bookings.update_status`, `reservations.view`, `teams.update`), admins included, in the inbox and by email. `bookings.update_status` is an employee default, so role-less employees now receive cancellation requests.

### Breaking: a guest escalation is no longer an "AI created a task" notice

When the Concierge escalates a guest, staff with `conversations.view` get `guest.escalated` (or, for a request to see or forget memories, `guest_memories.delete` holders get `guest.memory_request`) instead of `task.ai_created`.

### Changed

- Task assignments, trial reminders and the four notices above now also appear in the inbox.
- `reservation.whatsapp_created` is inbox-only by default; a user can switch its email on.
- `GET /api/notifications` takes `kind` and `hotel_id` filters, and hides the notices of hotels the user no longer reaches. `POST /api/notifications/read-all` takes the same filters.
- Notifications are deleted 90 days after they were created.

### New notices

`guest.escalated`, `guest.memory_request`, `task.overdue`, `import.failed`, `import.completed`, `voucher_email.failed`, `knowledge.blocked`, `knowledge.failed`, `insights.ready`, `summary.arrivals_without_room`, `summary.proactive_skipped`, `task.completed`, `account.access_changed`, `account.admin_changed`, `account.support_session` (email only), `billing.statement` (email only).

### New endpoints

- `GET /api/notification-preferences`: the notices the user can receive, each with `channels`, `email`, `email_default`, `mandatory`.
- `PUT /api/notification-preferences` with `{ "preferences": [{ "kind", "email" }] }`. Mandatory notices (billing, admin changes, support sessions) cannot have their email switched off: `422`. Works for a read-only account; `403` during impersonation.

### Frontend to-do

- Read `title`/`body` from the item, not from `data`; route with `link`; filter with `kind` and `hotel_id`.
- A notification settings screen from `GET`/`PUT /api/notification-preferences`: one email switch per kind with `email !== null`, disabled when `mandatory`.
- Show the hotel name next to each notice for users who reach several hotels.
