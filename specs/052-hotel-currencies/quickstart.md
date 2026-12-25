# Quickstart: Hotel Currencies

```bash
php artisan migrate:fresh --seed
php artisan test tests/Feature/Core --parallel --processes=4   # then Finance, Reservations, Activities, ImportExport
composer test
```

| # | Do | Expect |
| --- | --- | --- |
| 1 | Set EGP, accept USD | `currencies` is `["EGP","USD"]` on the hotel, for employees too |
| 2 | Set `XXX1` or a made-up code | `422` |
| 3 | Reservation without a currency | EGP |
| 4 | Reservation, sale or import row in GBP (form, import, AI tool) | refused, names Settings |
| 5 | Remove USD, then edit and pay an old USD reservation | allowed |
| 6 | Send `currency` on an activity or booking | `422` |
| 7 | Change the hotel currency, then re-price an activity | old currency until re-priced |
| 8 | Pay 15,000 EGP covering 300 of 600 USD | 300 USD left; EGP totals show 15,000 |
| 9 | Cross-currency with no `covered_amount`, or covering 400 of 300 | `422` |
| 10 | Void it | 600 USD left; gone from totals |
| 11 | Dashboard with 100 USD and 5,000 EGP today | two entries; never 5,100 |
