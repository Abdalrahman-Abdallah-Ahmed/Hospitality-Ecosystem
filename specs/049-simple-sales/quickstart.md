# Quickstart: Simple Sales

How to prove the feature works. Shapes and rules: [contracts/sales-api.md](contracts/sales-api.md),
[data-model.md](data-model.md).

## Setup

```bash
docker compose -f .postgres/compose.yaml up -d
php artisan migrate        # drops `transactions`: first check it holds nothing worth keeping
```

Set `FEATURE_SALES=true` in the local `.env` only. Tests set the switch themselves.

## Automated tests

Run one at a time; parallel runs share worker databases.

```bash
php artisan test tests/Feature/Finance --parallel --processes=4
php artisan test tests/Feature/Activities --parallel --processes=4
php artisan test tests/Feature/Recommendations --parallel --processes=4
./vendor/bin/pint
composer test              # the migration and config change make the full run mandatory
```

## Scenarios to cover

| # | Do | Expect |
| --- | --- | --- |
| 1 | Add a sale with a guest, and one without | Both listed; the second shows no guest |
| 2 | Add for a guest who had checked out before the time of sale | `422`, nothing saved |
| 3 | Pay a confirmed booking | One sale, booking `paid`, status unchanged |
| 4 | Pay the same booking on two connections at once | One `201`, one `409`, one sale |
| 5 | Pay a pending, cancelled and included booking | `422` each |
| 6 | Void a booking's sale | Leaves the totals; booking can be paid again |
| 7 | Edit or delete a sale through the model | Refused |
| 8 | Sales in two currencies and three categories, one voided | Summary equals the hand calculation |
| 9 | Sale at 00:30 hotel time on the 1st, hotel not in UTC | In that month, not the month before |
| 10 | Import 200 correct rows, then the same file again | 200 added, then 0 added and 200 already imported |
| 11 | Import with errors in three rows | All three listed, nothing saved |
| 12 | Amounts `1,200.50`, `1.200,50`, `12,50`, `EGP 500` | First is 1200.50; the others are errors |
| 13 | Move a guest from 204 to 310, then import sales for 204 from before and after the move | Before: that guest. After: not that guest |
| 14 | Import 5,000 rows | Under one minute. Measured 2026-12-25 with 100 stays and 200 booking codes: 7.2 s as CSV, 4.8 s as Excel, 28 queries |
| 15 | Each endpoint without its permission; another hotel's sale, stay and booking | `403`; `404` or `422` |
| 16 | Switch off | Every route `404`; no `paid` on bookings; no `sales` permissions listed |

## By hand, with the frontend

1. Follow the five journeys in [spec.md](spec.md) as an admin.
2. Repeat as an employee whose role has only `sales.view`: no Add, Import, Void or Mark as paid.
3. Switch the feature off and reload: no Sales menu, no Paid label.
