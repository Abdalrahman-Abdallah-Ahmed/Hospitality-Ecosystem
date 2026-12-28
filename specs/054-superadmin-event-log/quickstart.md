# Quickstart: Super Admin Event Log

Contract: [superadmin-event-log-api.md](contracts/superadmin-event-log-api.md). Schema: [data-model.md](data-model.md).

## Setup

```bash
docker compose -f .postgres/compose.yaml up -d
php artisan migrate
```

## Automated checks

One run at a time: parallel runs share the worker databases.

```bash
php artisan test tests/Feature/Superadmin --parallel --processes=4
php artisan test tests/Feature/Core --parallel --processes=4
php artisan test tests/Feature/Billing --parallel --processes=4
composer test        # full run with the invariants, before a commit
./vendor/bin/pint
```

## Scenarios

| # | Do | Expect |
| --- | --- | --- |
| 1 | As a super admin, suspend an account with a reason, edit a hotel, publish a plan version; open the log | Three entries, newest first, each with a name; the reason and the hotel's old and new values show |
| 2 | Filter by the account | The suspension and the hotel edit, not the plan version |
| 3 | Move the hotel to another account, then filter by the first account | The earlier edit is still there; the move is under the new account |
| 4 | Start and end an impersonation session, editing a guest in it | Start and end entries naming the user; no guest entry |
| 5 | Sign in with a wrong password, then the right one, then sign out | Three entries; the failed one has no actor |
| 6 | Create a booking and edit a shared knowledge article | Neither is in the log |
| 7 | Call both endpoints as an employee, an admin, an owner and in an impersonation session | `403` each time, also with an invalid filter |
| 8 | Read the hotel's log and its filter choices as its admin | No platform event, and no `plan` or `order` record type |
| 9 | Send `X-Locale: ar` | Actions and record types in Arabic |
| 10 | Expire a trial through its scheduled job | An entry with actor kind `system` |

## Speed (SC-004)

Create and migrate a database whose name ends in `_bench`. Check that `DB_DATABASE` names it before seeding, then run
`php artisan hardening:seed-volume --events=1000000 --platform-events=50000`. Time each single filter and
`/filters`. Each must stay under 2 seconds. Record the results in `docs/event-log-performance.md`.
