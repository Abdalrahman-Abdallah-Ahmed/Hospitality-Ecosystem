# Data Model: Staff Notifications (spec 037)

## NotificationKind (enum, `app/Enums/NotificationKind.php`)

One case per row of the spec's notice catalogue. For every new kind the value is also the stored
`notifications.type`. The billing kinds keep the detailed types they store today
(`billing.grace_started`, `billing.payment_succeeded`, …), so existing rows and the frontend's
handling of them stay valid. `storedTypes()` maps a kind to its type values, and
`fromStoredType()` maps back.

| Case value | Spec | Scope | Recipient rule | Default channels | Email default | Mandatory |
|---|---|---|---|---|---|---|
| `task.assigned` | E1 | hotel | assignees | database, mail | on | no |
| `task.ai_created` | E2 | hotel | `tasks.update` | database, mail | on | no |
| `booking.cancellation_requested` | E3 | hotel | `bookings.update_status` | database, mail | on | no |
| `reservation.whatsapp_created` | E4 | hotel | `reservations.view` | database, mail | **off** | no |
| `task.routing_problem` | E5 | hotel | `teams.update` | database, mail | on | no |
| `billing.trial_ending` | E6 | account | owner | database, mail | on | yes |
| `billing.standing` | E7 | account | owner + account admins | database, mail | on | yes |
| `billing.payment` | E7 | account | owner | database, mail | on | yes |
| `credits.threshold` | E7 | account | owner + account admins | database, mail | on | yes |
| `guest.escalated` | N1 | hotel | `conversations.view` | database, mail | on | no |
| `guest.memory_request` | N2 | hotel | `guest_memories.delete` | database, mail | on | no |
| `task.overdue` | N3 | hotel | assignees, then `tasks.update` | database, mail | on | no |
| `import.failed` | N4 | hotel | uploader | database, mail | on | no |
| `voucher_email.failed` | N6 | hotel | requester + `reservations.voucher_email` | database, mail | on | no |
| `account.admin_changed` | N7 | account | owner + user concerned | database, mail | on | yes |
| `knowledge.blocked` | N8 | hotel | uploader + `knowledge_documents.update` | database, mail | on | no |
| `import.completed` | N9 | hotel | uploader | database | — | no |
| `knowledge.failed` | N10 | hotel | uploader + `knowledge_documents.update` | database | — | no |
| `insights.ready` | N11 | hotel | `ai_insights.view` | database | — | no |
| `summary.arrivals_without_room` | N12 | hotel | `reservations.assign_room` | database | — | no |
| `summary.proactive_skipped` | N13 | hotel | `recommendations.view` | database | — | no |
| `task.completed` | N14 | hotel | task creator | database | — | no |
| `account.access_changed` | N15 | hotel | user concerned | database | — | no |
| `billing.statement` | N16 | account | owner | mail | on | no |
| `account.support_session` | N17 | account | user concerned | mail | on | yes |

- `credits.threshold` keeps its spec 035 value. `billing.standing` covers the stored types
  `billing.<BillingNoticeKind>`, and `billing.payment` covers `billing.payment_<kind>`.
- N5 is not a kind (research R4): it is a platform alert.
- Methods: `storedTypes()`, `fromStoredType()`, `scope()`, `permission(): ?Permission`, `channels(): list<'database'|'mail'>`,
  `emailByDefault(): bool`, `mandatory(): bool`, `emailConfigurable(): bool` (has mail and is
  not mandatory), `receivableBy(User $user): bool` (for the preferences list).

## notifications (existing, spec 035): no column change

`data` (jsonb) always carries:

| Key | Type | Notes |
|---|---|---|
| `title` | string | as today |
| `body` | string | as today; never guest conversation text, memory contents or card data |
| `hotel_id` | uuid or null | null for account-scope kinds |
| `link` | `{resource: string, id: uuid}` or null | e.g. `{resource: "tasks", id}`; null for summaries |
| kind-specific keys | | e.g. `threshold`, `counts`, `failure` |

New migration: index on `created_at` (pruning).
Retention: rows deleted 90 days after `created_at` (FR-012a).

## notification_receipts (new)

That an event already notified a user (FR-011).

| Column | Type | Rules |
|---|---|---|
| `id` | uuid PK | |
| `kind` | string | a `NotificationKind` value |
| `subject` | string(191) | event key, see research R5 |
| `user_id` | uuid FK → users, cascade on delete | |
| `created_at` | timestamp | pruned after 90 days |

Unique (`kind`, `subject`, `user_id`). Written with `insertOrIgnore` and never updated.
No soft deletes: it is a delivery marker, not a business record.

## notification_preferences (new)

| Column | Type | Rules |
|---|---|---|
| `id` | uuid PK | |
| `user_id` | uuid FK → users, cascade on delete | |
| `kind` | string | a `NotificationKind` value where `emailConfigurable()` is true |
| `email` | boolean | |
| `created_at`, `updated_at` | timestamps | |

Unique (`user_id`, `kind`). A missing row means `emailByDefault()`. Owned by the user, not by
a hotel (no `BelongsToHotel`): a preference applies in every hotel (FR-014).
Model `NotificationPreference`: `HasUuids`, explicit `$fillable`/`$casts`, written with
`updateOrCreate`. No `SoftDeletes` (see plan, Complexity Tracking).

## Relationships

- `User` hasMany `NotificationPreference`; `User::wantsEmail(NotificationKind)` reads it.
- `notification_receipts.user_id` → `users`.

## State: overdue task (N3)

```
open task, due_date passes ──► assignee notice (receipt …:assignee)
            │ still open at due_date + 2h
            ▼
      tasks.update notice (receipt …:supervisors)
due_date changed ──► new subject, so the cycle can repeat
completed / cancelled ──► nothing further (shouldSend re-checks status)
```
