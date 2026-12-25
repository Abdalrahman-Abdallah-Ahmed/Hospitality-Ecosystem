# Quickstart: Unified Activity Log

How to prove the feature works. Shapes are in [contracts/event-log-api.md](contracts/event-log-api.md).

## Prerequisites

```bash
docker compose -f .postgres/compose.yaml up -d
php artisan migrate
```

## Automated checks

Run one test run at a time on this machine; they share worker databases.

```bash
php artisan test tests/Feature/Core --parallel --processes=4
php artisan test tests/Feature/AiPlatform --parallel --processes=4
php artisan test tests/Feature/Recommendations --parallel --processes=4
composer test
```

| Must be covered | Folder |
| --- | --- |
| Order, paging with equal times, every filter alone and combined, hotel-local dates, `422` naming the filter | `Core/` |
| Each FR-015 model: one entry on create, update, delete; none when nothing changed | `Core/` |
| No password, code, hash or token in any stored row | `Core/` |
| Sign-in, sign-out, wrong password, wrong second step, suspended; unknown email records nothing | `Core/` |
| An account-wide setting: one entry per hotel of the account, none in another account | `Core/` |
| Super admin platform writes to a user or hotel do not appear; a session's writes do | `Superadmin/` |
| Each AI write tool leaves one entry per changed record; refusals, failures, runs and outreach are present | `AiPlatform/` |
| A guest's answer to a pitch appears once | `Recommendations/` |
| Admin `200`; employee with every permission `403`, while record history still works | `Invariants/` |
| `actor_kind=ai_agent` returns every AI entry of each category, and nothing else | `AiPlatform/` |
| Another hotel's entries never appear; no cost in any body | `Invariants/` |
| Existing AI rows are carried over once by the migration | `AiPlatform/` |

## By hand

1. Sign in as an admin and edit a reservation. Create an employee, then delete them.
2. Enter a wrong password for a known account.
3. Call `GET /api/event-log`. Expect all of these, newest first, with the deleted employee's name still shown.
4. Filter by that employee's id, then by `event_type=user.sign_in_failed`.
5. Call it with an employee's token. Expect `403`.
6. Call `GET /api/ai-activity`. Expect `404`.
7. Call it with `actor_kind=ai_agent`. Expect AI runs, AI changes and guest outreach, and no staff or system entry.
8. In the frontend, open `/ai-activity?conversation=<id>`. Expect the activity log with "AI activity only" on and that conversation selected. The menu has no "AI Activity" item.

## Performance (SC-004)

On a database whose name ends in `_bench`, seed one hotel with 1 million entries through the new `--events` option of `hardening:seed-volume`. It inserts with one `generate_series` statement, to finish in about a minute. Time the first page and the filters endpoint, with no filter and with each filter alone, including a value that matches one row. Each must answer within 2 seconds. Record the numbers in `docs/`, and add an index only where one misses.
