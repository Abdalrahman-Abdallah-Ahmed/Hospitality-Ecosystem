# Quickstart: Reservation Payments

Shapes and rules: [contract](contracts/reservation-payments-api.md), [data model](data-model.md).

## Run

```bash
docker compose -f .postgres/compose.yaml up -d
php artisan migrate
php artisan test tests/Feature/Finance --parallel --processes=4
php artisan test tests/Feature/Reservations --parallel --processes=4
./vendor/bin/pint
composer test
```

Set `FEATURE_SALES=true` in the local `.env` to try it by hand. Tests set the switch themselves.

## Scenarios to cover

| # | Do | Expect |
| --- | --- | --- |
| 1 | Pay 200 of 600, then with no amount | 200 and 400; `partly_paid`, then `paid`; two sales in `rooms` |
| 2 | Pay 500 with 400 left | `422` naming 400.00; nothing saved |
| 3 | Pay when nothing is left | `409` |
| 4 | Two connections pay the last 400 | One sale |
| 5 | Pay while another connection cancels or lowers the value | Decided on what was committed |
| 6 | Amounts that add up only in cents: 0.10 and 0.20 of 0.30 | `paid` |
| 7 | Void the 400 | Left is 400 again; Rooms total drops |
| 8 | Lower the value to 100 after paying 200 | `paid`, left 0.00, cannot be paid |
| 9 | Reservation with value 0 | Amount required; no limit; never `paid` |
| 10 | Each status | Only cancelled is refused; the status never changes |
| 11 | Cancel or delete after a deposit | The sale stays and shows the code |
| 12 | Change the currency with a payment, and after voiding it | `422`, then allowed |
| 13 | `rooms` in the add form and in an import row | Refused, pointing to the reservation |
| 14 | Without `sales.add`, `reservations.view`, `sales.view`; another hotel | `403`; no `payments`; `404` |
| 15 | List of 1 and of 20 reservations | Same number of queries |
| 16 | Switch off | `404`; no `payment` on reservations; edits unchanged |

## By hand

Follow the three stories in [spec.md](spec.md) once the screens are done.
