# Quickstart: validating spec 037

## Prerequisites

```bash
docker compose -f .postgres/compose.yaml up -d
php artisan migrate
```

## Automated checks

```bash
php artisan test tests/Feature/Core --parallel --processes=4         # inbox, preferences, recipients, N7, N15, N17, pruning
php artisan test tests/Feature/Tasks tests/Feature/Concierge          # E1, E2, N1, N2, N3, N14
php artisan test tests/Feature/Activities tests/Feature/Housekeeping  # E3, E5
php artisan test tests/Feature/ImportExport tests/Feature/Knowledge   # N4, N9, N8, N10
php artisan test tests/Feature/Reservations tests/Feature/Recommendations tests/Feature/AiPlatform  # E4, N6, N12, N13, N11
php artisan test tests/Feature/Billing                                # E6, E7, N16
composer test                                                         # full run, with the invariant tests
```

## Scenarios the tests must cover

| # | Scenario | Expected |
|---|---|---|
| 1 | Employee whose role grants `bookings.update_status`, and one whose role does not; guest asks to cancel | First employee and admins get inbox + mail; second gets nothing (US1) |
| 2 | Same employee, permission removed between event and queue run | Nothing delivered (FR-003) |
| 3 | Employee holding the permission, but in hotel B only | Nothing for a hotel A event |
| 4 | Concierge escalation, then a second message from the guest | One `guest.escalated` per `conversations.view` holder, no second one (US2) |
| 5 | Memory request escalation | `guest.memory_request` to `guest_memories.delete` holders, no `guest.escalated` |
| 6 | Task due 1 h ago; run overdue job twice; then 2 h later | One assignee notice; then one `tasks.update` notice |
| 7 | User switches email off for `task.overdue` | Inbox row, no mail |
| 8 | `PUT` with `billing.standing` email false | 422, mandatory |
| 9 | Hotel with no `reservations.assign_room` holder | Falls back to admins; warning logged |
| 10 | `GET /notifications?hotel_id=` after the user lost access to that hotel | Those notices hidden |
| 11 | Notification 91 days old; prune job | Deleted; 89-day one kept |
| 12 | Super admin starts impersonation | Target gets mail `account.support_session`; no inbox row |
| 13 | Daily summary job at 08:00 local with no arrivals missing a room | No notice |
| 14 | Guest-facing WhatsApp send fails with 401 | One platform alert within the cooldown; no hotel notice |
| 15 | Read-only (expired) account updates preferences | 200 |
| 16 | Support session `PUT /notification-preferences` | 403 |

## Manual check (optional)

```bash
composer dev
# As an employee with conversations.view, have the Concierge escalate a guest,
# then GET /api/notifications?kind=guest.escalated with X-API-KEY and the bearer token.
```

## Finish

1. Run `/simplify` on the changed code.
2. Rerun the module runs above.
3. Run `./vendor/bin/pint` and `composer test`.
