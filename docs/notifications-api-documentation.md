# Notifications API Documentation

> **Language (spec 053):** `message` and `errors` follow the `X-Locale` header; codes and data never change. See [localization.md](localization.md).

The signed-in user's notices: the in-app inbox (spec 035) and, since spec 037, which notices also reach them by email. Every user sees and changes only their own.

All endpoints sit under `/api`, behind the usual hotel route stack, for any signed-in hotel user. No staff-role permission is needed.

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/notifications` | Own notifications, newest first |
| POST | `/notifications/{id}/read` | Mark one read |
| POST | `/notifications/read-all` | Mark all read |
| GET | `/notification-preferences` | The notices the user can receive, and whether each emails them |
| PUT | `/notification-preferences` | Switch email on or off per notice |

## Who receives a notice

A staff notice goes to the users who **hold the permission to act on it** in the hotel it concerns, not to "the admins". Admins hold every permission, so they always receive it. An employee receives it when their staff role (or the employee defaults, with no role) grants the permission and they reach the hotel (home hotel or membership).

- Permission and hotel access are checked again when the notice is sent: a user who lost either in between gets nothing.
- When nobody qualifies, the notice goes to the hotel's admins, then the account owner, and the gap is logged.
- The user whose own action caused the event is not told about it, except for the security notices (`account.admin_changed`, `account.support_session`).
- Suspended users and super admins never receive hotel notices.
- One event sends at most one notice per user and channel.
- Notice text never contains guest conversation text, guest memory contents, card data or credentials.
- Notices are sent in the recipient's language (spec 039): their own choice, else their home hotel's default language, else English. Every text exists in English and Arabic. The greeting is translated; the detail lines of some richer emails (task, booking, reservation notices) are still English only.
- A hotel can turn a notice kind off, and set whether it emails users who have not chosen. The account owner can set both for every hotel. Mandatory notices can't be turned off. See [settings-api-documentation.md](settings-api-documentation.md#notifications).
- Each user can set quiet hours with no notice emails. Mandatory notices, `guest.escalated`, `ai_cap.reached` and `credit_limit.reached` are emailed anyway. See [settings-api-documentation.md](settings-api-documentation.md#personal-settings).

## Notice kinds

`kind` is the catalogue entry. `type` is what is stored: the same as `kind`, except billing notices, which keep their detailed types (for example `billing.grace_started` for the `billing.standing` kind).

| Kind | When | Who | Channels | Email can be switched off |
| --- | --- | --- | --- | --- |
| `task.assigned` | A task is assigned to the user or their Housekeeping/Maintenance team | The assignees | inbox, email | yes |
| `task.ai_created` | An AI agent creates a task | `tasks.update` | inbox, email | yes |
| `booking.cancellation_requested` | A guest asks the Concierge to cancel a booking | `bookings.update_status` | inbox, email | yes |
| `booking.approval_needed` | A guest's booking in chat waits for staff; sent once more, with `reminder: true`, if it still waits after 6 hours or halfway to its start (*2026-12-22*) | `bookings.update_status` | inbox, email | yes |
| `booking.concierge_confirmed` | The Concierge confirmed a guest's booking at once (*2026-12-22*) | `bookings.update_status` | inbox; email **off** by default | yes |
| `reservation.whatsapp_created` | A reservation is created through WhatsApp | `reservations.view` | inbox; email **off** by default | yes |
| `task.routing_problem` | An automatic housekeeping/maintenance task has no team or no members | `teams.update` | inbox, email | yes |
| `guest.escalated` | The Concierge hands a guest to staff | `conversations.view` | inbox, email | yes |
| `guest.memory_request` | A guest asks to see or forget what the hotel remembers | `guest_memories.delete` | inbox, email | yes |
| `task.overdue` | An open task passes its due date; again to supervisors 2 hours later | The assignees, then `tasks.update` | inbox, email | yes |
| `import.failed` | A reservation import stops | The uploader | inbox, email | yes |
| `import.completed` | A reservation import finishes | The uploader | inbox | — |
| `voucher_email.failed` | A voucher email cannot be delivered | The requester and `reservations.voucher_email` | inbox, email | yes |
| `knowledge.blocked` | A knowledge document is not indexed because of credits or the subscription | The uploader and `knowledge_documents.update` | inbox, email | yes |
| `knowledge.failed` | A knowledge document fails to index for another reason | The uploader and `knowledge_documents.update` | inbox | — |
| `insights.ready` | A new set of AI insights is generated | `ai_insights.view` | inbox | — |
| `summary.arrivals_without_room` | Once a day from 08:00 hotel time (a late run catches up): today's arrivals with no room, if any | `reservations.assign_room` | inbox | — |
| `summary.proactive_skipped` | Once a day from 08:00 hotel time (a late run catches up): yesterday's planned guest messages not sent, if any | `recommendations.view` | inbox | — |
| `task.completed` | Someone else completes a task the user created | The task's creator | inbox | — |
| `account.access_changed` | The employee's staff role, or its permissions, changed | The employee | inbox | — |
| `account.admin_changed` | A user becomes or stops being an admin, an admin is removed, or the owner role moves | The owner and the user concerned | inbox, email | **no** |
| `account.support_session` | Platform support starts a session as the user | The user | email only | **no** |
| `ai_cap.near` | The hotel's AI concierge reached 80 % of its daily message cap (*spec 039*) | The hotel's admins and the account owner | inbox, email | yes |
| `ai_cap.reached` | The cap is reached: guests are handed to staff until tomorrow (*spec 039*) | The hotel's admins and the account owner | inbox, email (also in quiet hours) | yes |
| `credit_limit.near` | A hotel reached 80 % of the monthly credit limit its owner set (*spec 039*) | The hotel's admins and the account owner | inbox, email | yes |
| `credit_limit.reached` | The hotel's limit is reached: its AI has stopped (*spec 039*) | The hotel's admins and the account owner | inbox, email (also in quiet hours) | yes |
| `account.login_alert` | The account signed in from a new device (*spec 039*) | The user | email only | **no** |
| `account.two_factor_reset` | Someone allowed to edit the user turned off their two-factor login (*spec 039*) | The user | inbox, email | **no** |
| `billing.trial_ending` | The trial ends soon (naming the Free plan when one is published, `moves_to_free: true` in `data`), or has ended read-only | The owner | inbox, email | **no** |
| `billing.standing` | Grace, billing suspension, expiry, restored, the move to the Free plan (`billing.moved_to_free`, spec 044, with `included_credits`, `ai_features`, `max_hotels`, `max_rooms_per_hotel`), and two notices about a plan the account outgrew (spec 045): `billing.change_dropped` (a plan the owner scheduled no longer fits at the period end; the account renews on its current plan) and `billing.free_not_fitting` (a cancelled account is over the Free plan's limits and becomes read-only). Both carry `plan`, `limit` (`hotels` or `rooms`), `max`, `current` and `hotel` (`{ id, name }`). `hotel` is `null`, and `current` is left out, for a recipient who cannot open that hotel, in the inbox as in the email; the text then says only that one of the hotels has more rooms | The owner and the account's admins | inbox, email | **no** |
| `billing.payment` | An order was paid | The owner | inbox, email | **no** |
| `credits.threshold` | 80 % of the period's AI credits used, or none left | The owner and the account's admins | inbox, email | **no** |
| `billing.statement` | A billing period closed: credits used, top-ups, payments | The owner | email only | yes |

A broken WhatsApp connection is not a hotel notice: every hotel shares the platform's one number, so it is a platform alert to the platform owner.

## GET /notifications → 200

Query: `unread` (`1` for unread only), `kind` (one kind above; matches all its stored types), `hotel_id` (uuid), `page`, `per_page` (max 100). An unknown `kind` is `422`.

The list hides the notices of hotels the user no longer reaches. Notices about the whole account (`hotel_id: null`) always show. `meta.unread_count` follows the same visibility and filters.

```json
{
  "data": [
    {
      "id": "…",
      "type": "guest.escalated",
      "kind": "guest.escalated",
      "title": "A guest needs a person",
      "body": "Sara Ali asked for staff help at Nile View Hotel.",
      "hotel_id": "…",
      "link": { "resource": "tasks", "id": "…" },
      "data": { "guest_id": "…" },
      "read_at": null,
      "created_at": "2026-12-06T09:14:00+00:00"
    }
  ],
  "meta": { "unread_count": 3, "current_page": 1, "per_page": 15, "total": 9 }
}
```

- `link` names the record to open (`tasks`, `reservations`, `guests`, `reservation-imports`, `knowledge-documents`), or is `null`.
- `data` holds the kind's own facts, for example `threshold` and `balance` for `credits.threshold`, `counts` for `import.completed`, `failure` for `knowledge.*`, `stage` and `due_date` for `task.overdue`, `items` for the summaries.

Notifications are deleted 90 days after they were created, read or not.

## POST /notifications/{id}/read → 200

Body: the notification with `read_at` set. Another user's id is `404`.

## POST /notifications/read-all → 200

Takes the same `kind` and `hotel_id` filters as the list, and marks only what they match. `body: null`. Read the list again for the new unread count.

## GET /notification-preferences → 200

The kinds the user can receive with their current role and permissions, in the catalogue order.

```json
{
  "message": "Notification preferences fetched successfully.",
  "code": 200,
  "body": [
    { "kind": "task.assigned", "channels": ["database", "mail"], "email": true, "email_default": true, "mandatory": false },
    { "kind": "reservation.whatsapp_created", "channels": ["database", "mail"], "email": false, "email_default": false, "mandatory": false },
    { "kind": "insights.ready", "channels": ["database"], "email": null, "email_default": null, "mandatory": false },
    { "kind": "billing.standing", "channels": ["database", "mail"], "email": true, "email_default": true, "mandatory": true }
  ]
}
```

`email` is `null` for a kind that is never emailed. `email` and `email_default` are read against the hotel the request works in, so a hotel's `email_default` setting shows here as it applies to delivery. The inbox always receives every inbox kind, whatever `email` says.

## PUT /notification-preferences → 200

```json
{ "preferences": [ { "kind": "task.overdue", "email": false } ] }
```

Only the kinds sent are changed. The body is the same list as `GET`, after the change.

| Rule | Error |
| --- | --- |
| `preferences`: 1–50 items, each with `kind` and boolean `email` | 422 |
| `kind` is not a notice kind | 422 |
| A mandatory kind with `email: false` | 422 `"<kind> is mandatory; its email cannot be switched off."` |
| A kind with no email channel | 422 |
| A kind the user does not receive | 422 |

Works for a read-only (expired) account. During impersonation, `GET` works and `PUT` is `403`, so a support session never changes a user's settings.
