# Research: Staff Notifications (spec 037)

Every decision below was settled by reading the code on `main` (31e574b). No open
NEEDS CLARIFICATION remains.

## R1. Where the catalogue lives

- **Decision**: One backed enum, `App\Enums\NotificationKind`, one case per catalogue row
  (`task.assigned`, `guest.escalated`, …). Each case answers `channels()` (the default),
  `mandatory()`, `emailByDefault()`, `scope()` (hotel or account) and `permission()`
  (the `Permission` a recipient must hold, or null when the recipient is a named person).
- **Rationale**: The preferences endpoint, the inbox filter, the recipient resolver and the
  docs all need the same list. An enum is the project's pattern for every type column
  (CLAUDE.md, Layers), and `GET /api/permissions` already shows the enum-driven approach.
- **Alternatives**: A config file (not type-checked, and drifts from the classes); a
  `notification_kinds` table (data the code depends on, with nothing to administer).

## R2. Recipient resolution and permissions (FR-001 – FR-006)

- **Decision**: A new service, `App\Services\Notifications\NotificationRecipients`:
  - `holding(Permission $p, string $hotelId, ?User $actor = null)`: users from
    `User::attachedToHotel([$hotelId])`, with super admins, soft-deleted users and
    `refusedBySuspension()` removed, then filtered in PHP by `hasPermission($p)`. Staff
    roles are eager-loaded. The actor is removed (FR-006).
  - `orFallback(...)`: an empty result falls back to `Hotel::admins()`, then
    `AccountRecipients::owner()`, and logs a warning naming the kind and hotel (FR-004).
  - `person(User $u, string $hotelId)`: the named person, kept only if
    `accessibleHotelIds()` still contains the hotel (FR-002).
- **Delivery-time recheck (FR-003)**: a shared trait, `Notifications\Concerns\RoutedByKind`
  (built on `ChannelsByKind`, which alone gives `via()`, retries and failure logging and is
  all the billing classes use, so no recheck can block a billing notice),
  provides `via()` (the kind's channels minus email when the user's preference is off) and
  `shouldSend()` (the user still reaches the hotel, still holds the permission, is not
  suspended or deleted, and the subject record still exists). Laravel calls `shouldSend()`
  per notifiable and channel inside the queued job. Existing classes keep their extra
  `shouldSend()` checks (for example, task not completed) by calling the parent.
- **Tenancy**: queued notifications run with no `TenantContext`, which is unrestricted, so
  reading the staff role works. Hotel-scoped subject lookups use the model's own id, and no
  query relies on the scope. This is the same as today's queued notices.
- **Employees' permissions**: one staff role per employee (`users.staff_role_id`), so "holds
  the permission in that hotel" means "reaches the hotel and the role grants it". This
  matches `ChecksPermissions`.
- **Alternatives**: Filtering by permission in SQL. `staff_roles.permissions` is JSON, so a
  `jsonb ?` query would work, but defaults for role-less employees and the admin bypass
  would then exist in two places. The PHP filter reuses `User::permissions()`, the single
  source of truth. Hotel staff lists are small (tens of users).

## R3. Existing notices: what changes

| Kind | Today | Change |
|---|---|---|
| `TaskAssignedNotification` | mail | `mail` + `database`; keeps `TaskNotificationReceipt` |
| `AiTaskCreatedNotification` | mail to `Hotel::admins()` | `tasks.update` holders; both |
| `BookingCancellationRequestedNotification` | mail to admins | `bookings.update_status` holders; both; the existing no-admin log becomes the generic fallback |
| `WhatsAppReservationCreatedNotification` | mail to admins | `reservations.view` holders; database; email off by default |
| `HousekeepingRoutingNotification` | mail to admins | `teams.update` holders; both; keeps its per-day `Cache::add` |
| `TrialEndingNotification` | mail to owner | both |
| Billing standing / payment / credit threshold | both, to `AccountRecipients::for()` (owner + every admin of the account) | unchanged; they adopt the kind for mandatory email and inbox filtering |

`CreationNotificationService::admins()` is removed. Every caller goes through
`NotificationRecipients`.

## R4. Spec corrections found in code

- **N5 "WhatsApp connection down"**: there is no per-hotel connection.
  `WhatsAppMessageService` uses the platform's one shared number and token. A rejected
  token is a platform fault that no hotel user can fix. **Decision**: N5 becomes a
  platform alert to the platform owner (`PlatformAlerts::send`, email, 60-minute
  cooldown). It is raised when a guest-facing send fails with an authentication error
  (HTTP 401/403 or Graph error code 190). It is no longer a hotel notice, so it drops out
  of the mandatory list. Spec updated.
- **E7 recipients**: billing notices already go to the owner **and every admin of the
  account** (spec 035 clarification 2026-12-02, `AccountRecipients::for`). The spec row now
  says so. Trial reminders (E6) stay owner-only.

## R5. One notice per event (FR-011)

- **Decision**: a new table `notification_receipts` (`kind`, `subject`, `user_id`, unique
  across the three). Before notifying, the sender `insertOrIgnore`s one row per recipient
  and notifies only those whose insert landed. This is the pattern `TaskNotificationReceipt`
  already uses. `subject` is a short string chosen by the trigger:
  - `task:{id}` (N14), `task:{id}:due:{due_date}:assignee` and `…:supervisors` (N3; a new
    due date allows a new notice)
  - `escalation:{taskId}` (N1/N2; a repeated escalation reuses the open task, so it never
    sends again)
  - `import:{id}`, `voucher-email:{id}`, `knowledge:{documentId}:{failure}`, `insights:{id}`,
    `role:{userId}:{staffRoleId}:{updated_at}`, `arrivals:{hotelId}:{date}`,
    `proactive-skips:{hotelId}:{date}`, `statement:{periodId}`, `impersonation:{tokenId}`
- `TaskNotificationReceipt` stays: it has reassignment semantics (rows deleted when the
  assignment moves away), which the generic table does not need.
- The per-day `Cache::add` for routing problems stays. It dedupes per hotel per day rather
  than per recipient.
- **Retention**: receipts older than 90 days are pruned with the notifications (R8). None of
  them guards an event that could recur after 90 days.

## R6. Trigger points

| Kind | Fired from |
|---|---|
| N1 / N2 | `GuestRequestService::escalate()`. On a new escalation, replaces `taskCreated(createdByAi: true)`'s admin notice with N1, or with N2 when `$requestType` is set (`guest_memories.delete`). The assignee notice for the task is unchanged. |
| N3 | New `NotifyOverdueTasksJob`, every 15 minutes, `default` lane. Takes open tasks (`pending`, `in_progress`) with `due_date <= now`, grouped by hotel, each hotel inside `runForHotel`. Assignee notice at once; `tasks.update` notice when `due_date <= now - 2h`. |
| N4 / N9 | `PrepareReservationImportJob::failed()` and `WriteReservationImportJob::failed()` (N4); `ReservationImportCompleter`, where it sets `COMPLETED` (N9, with the per-outcome row counts). Recipient: `uploaded_by`. |
| N6 | `SendReservationVoucherEmailJob`, where it finishes a request as `FAILED` (including `failed()`). Recipients: `requested_by` plus `reservations.voucher_email` holders. |
| N7 | `UserController::store/update/destroy` when `role` becomes or stops being `admin`; `UserAdministration` (super admin) for the same and for `group_role` changes. Recipients: owner and the user concerned (both kept even if one is the actor, because it is a security notice; FR-006 has an exception for N7). |
| N8 / N10 | `IndexKnowledgeDocumentJob::failPermanently()` and `failed()`. `CREDITS_EXHAUSTED`, `SUBSCRIPTION_INACTIVE` and `USAGE_LIMIT_REACHED` → N8; any other code → N10. Recipients: `uploaded_by` plus `knowledge_documents.update` holders. |
| N11 | `CreateAiInsightsJob`, after `AiInsights::create`. Recipients: `ai_insights.view` holders. |
| N12 / N13 | New `SendDailyNotificationSummariesJob`, hourly, `default` lane. Picks hotels whose local time is 08:00–08:59 (the `StartHousekeepingDayJob` pattern). N12: reservations arriving today with a `reserved` reservation room with no room. N13: proactive messages `skipped` in the previous local day, counted by `ProactiveSkipReason`. Sent only when there is something to report. |
| N14 | `TaskCommands`, where a task moves to `completed`, when the actor is not `created_by_user_id` (and that field is set). |
| N15 | `UserController::update` when `staff_role_id` changes; `StaffRoleController::update` when `permissions` change (every user of the role). |
| N16 | `Subscriptions::renew()` after the period rolls. `CreditStatement::usage()` for the closed period, plus top-up orders and payments in it. Owner only. |
| N17 | `Impersonation::start()`, after commit, `mail` only. |

All triggers send after commit (`afterCommit()` on the notification, or `DB::afterCommit`),
so a rolled-back write sends nothing (FR-012).

## R7. Inbox: hotel and kind

- **Decision**: no schema change to `notifications`. `toArray()` (via the trait) always
  writes `hotel_id` (null for account-level kinds) and `link`
  (`{resource, id}` for the frontend to route). `databaseType()` returns the kind's value. Billing classes keep their detailed types
  (`billing.grace_started`, …), which `NotificationKind::storedTypes()` maps to.
  `GET /notifications` gains `hotel_id` and `kind` filters, using `data->>'hotel_id'` and
  `type IN storedTypes()`.
- **Visibility**: the list hides notices of hotels the user can no longer reach
  (`data->>'hotel_id'` not in `accessibleHotelIds()`, null always shown). Losing access to a
  hotel also hides its old notices, which supports least privilege.
- **Response**: `NotificationResource` adds top-level `kind`, `hotel_id` and `link`, taken out of
  `data`. This is additive.
- **Alternatives**: a real `hotel_id` column filled by a custom database channel. That
  means a new channel class and a migration for a filter the jsonb read covers at this
  volume (90-day window). Rejected.

## R8. Retention (FR-012a)

- **Decision**: a new `PruneNotificationsJob`, daily at 04:45, `default` lane. It deletes
  `notifications` and `notification_receipts` older than 90 days in chunks. A new migration
  adds an index on `notifications.created_at`.
- `PruneNotificationsJob` touches no hotel data through a model scope (plain table
  deletes), so it is listed in `tests/Inventory/entry_points.php` as tenant-neutral, like
  `PruneReservationImportPreviewsJob`.

## R9. Email preferences (FR-013 – FR-016, FR-030)

- **Decision**: a new table `notification_preferences` (`user_id`, `kind`, `email` boolean,
  unique `user_id`+`kind`). A missing row means the kind's default.
  - `GET /api/notification-preferences` lists the kinds the user can receive now: hotel
    kinds whose permission the user holds (named-person kinds always), and account kinds
    only for the owner (and admins for billing).
  - `PUT /api/notification-preferences` takes `{preferences: [{kind, email}]}`. It returns
    `422` for an unknown kind, and also for a mandatory kind sent with `email:false`.
- **Middleware**: both routes are open to any signed-in hotel user, with no permission
  (FR-030). `PUT` runs `withoutMiddleware('subscription_active')` (read-only accounts may
  change it; add to `SubscriptionRouteInventoryTest`) and `not_impersonating` (a support
  session may not change it).
- **Model**: `NotificationPreference` belongs to the user, not to a hotel, so it has no
  `BelongsToHotel`. The project rule is `SoftDeletes` for models, but a preference is a
  setting that is overwritten, not a record. It uses `updateOrCreate`, with no soft delete;
  noted in Complexity Tracking.

## R10. Queue lanes and failure isolation

- Queued notifications keep `default`, N1 included: `QueueLaneTest` requires every queued
  notification to stay on the default lane (found during implementation). The `default`
  lane meets SC-002 (inbox within 1 minute) under normal load.
- Laravel queues one job per notifiable per channel, so a failed email never loses the
  inbox row (the `CreditThresholdNotification` note already relies on this).
- The two new scheduled jobs pick their lane in the constructor, keep `$timeout` < 360 s, and
  run hotel work in `runForHotel` (`QueueLaneTest`, `JobTenantIsolationTest`).
