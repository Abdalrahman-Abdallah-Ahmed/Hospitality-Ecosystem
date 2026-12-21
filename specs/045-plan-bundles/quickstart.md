# Quickstart: validating plan bundles

## Prerequisites

```bash
docker compose -f .postgres/compose.yaml up -d
php artisan migrate   # converts existing plans, terms and order lines in place
```

## Tests

One run at a time on this machine: parallel runs share the worker databases (CLAUDE.md).

```bash
php artisan test tests/Feature/Billing --parallel --processes=4      # after most edits
php artisan test tests/Feature/<Module> --parallel --processes=4     # Superadmin, Rooms, ImportExport, Core, AiPlatform
composer test                                                        # once, before the commit
```

## Scenarios

| # | Scenario | Expected |
| --- | --- | --- |
| 1 | `GET /plans` | Price, limits, credits, features; no `bands` |
| 2 | Trial with 2 hotels of 20 rooms (raised trial limit) chooses 3 × 30 | First order = the plan's price, one line |
| 3 | A hotel of 45 rooms, plan of 30 per hotel | `422 plan_limit`, `rooms`, names the hotel |
| 4 | 4 hotels, plan of 3 | `422 plan_limit`, `hotels` |
| 5 | Two hotels at 30 and 10 of 30 rooms | First refuses a room, second accepts |
| 6 | Same limit through setup, import, advisor tool | Refused each way |
| 7 | A hotel of 45 rooms moved in or restored on a 30-room plan | Refused |
| 8 | Upgrade halfway through the period | Half the price difference, credit difference granted |
| 9 | Hotel added within the limit | No order |
| 10 | Renewal with 3 hotels | One line, the plan's price |
| 11 | Smaller plan scheduled, then outgrown | Renews on the current plan, `change_dropped` |
| 12 | Free chosen, then outgrown | Read-only, no order, `free_not_fitting` |
| 13 | Migration scheduled, then outgrown | Current version kept, no notice |
| 14 | Custom terms: price, 5 hotels, unlimited rooms | Next order and limits use them |
| 15 | Free plan with a price, or a custom price on Free | `422` |
| 16 | Another account's hotels | Never counted or named |
| 17 | Migration on a database with old plans, terms and orders | Price from the first band, terms converted, order amounts unchanged |
| 18 | An admin of one hotel receives a notice about another hotel | The hotel is not named; the owner sees it |
| 19 | A choice is outgrown before it is paid | Payment starts the plan; adding a room is refused |
| 20 | A super admin assigns a plan the account does not fit | `422 plan_limit` |

Field shapes: [tenant-api.md](contracts/tenant-api.md), [superadmin-api.md](contracts/superadmin-api.md).
