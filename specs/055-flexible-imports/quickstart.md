# Quickstart: Flexible Imports

```bash
php artisan migrate
php artisan queue:work --queue=imports        # or composer dev
php artisan test tests/Feature/ImportExport --parallel --processes=4
php artisan test tests/Feature/Finance --parallel --processes=4
composer test
```

API: [contracts/imports-api.md](contracts/imports-api.md). Fields: [data-model.md](data-model.md).

| # | Do | Expect |
| --- | --- | --- |
| 1 | Upload rooms with headings `Rm`, `Category`, `Flr`; check, then import | rooms added, available and clean |
| 2 | Leave `DBL` unmatched, then match it | one unknown name with its row count; then no error |
| 3 | Import the same file again | 0 added, all unchanged |
| 4 | Three wrong rows out of 50 | `failed`, nothing saved, all three listed with file row numbers |
| 5 | Update an occupied room's floor | only the floor changes |
| 6 | A file one room over the plan limit | one file-level error with `limit`; nothing saved |
| 7 | Activities with only name and price | only prices change; an empty price keeps the old one |
| 8 | A new activity without a price | error |
| 9 | An update that closes an activity on a booked day | booking unchanged, `bookings_affected` is 1 |
| 10 | A POS export with separate date and time columns and one category for the file | same sales and guests as the template gives |
| 11 | Today's sales template filled in | arrives fully matched |
| 12 | A workbook with data on sheet 3; title lines above the header | the user picks both; row numbers are the file's |
| 13 | Second file with the same headings | suggested as last time; another kind and another hotel see none of it |
| 14 | Press Import twice quickly | one import; the second gets `409` |
| 15 | Kill the worker during an import, start it again | everything or nothing saved, never twice |
| 16 | An employee with `rooms.create` only | `403`; with `rooms.update` too, allowed |
| 17 | `X-Locale: ar` with Arabic headings, digits and choices | read; messages in Arabic |
| 18 | Wait past 24 hours, run the scheduler | row and file gone |
| 19 | 5,000 new rooms, 5,000 new activities | each done in under a minute (SC-006); note the times here |
| 20 | Every reservation import test | passes unchanged |

## Measured (2026-12-30, development machine, three runs at once)

| 5,000 new rows | Upload to screen | Check | Import |
| --- | --- | --- | --- |
| Rooms | 0.9 s | 2.2 s | 28.2 s |
| Activities | 1.1 s | 2.8 s | 28.9 s |
| Sales | 1.1 s | 1.3 s | 1.9 s |
