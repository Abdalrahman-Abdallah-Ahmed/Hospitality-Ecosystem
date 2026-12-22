# Quickstart: Checking Country Codes on Phone Numbers

## Before you start

```bash
docker compose -f .postgres/compose.yaml up -d
```

Run one test run at a time.

## Automated

```bash
php artisan test tests/Feature/Concierge --parallel --processes=4
php artisan test tests/Feature/Reservations --parallel --processes=4
php artisan test tests/Feature/ImportExport --parallel --processes=4
php artisan test tests/Feature/Core --parallel --processes=4
php artisan test tests/Feature/Superadmin --parallel --processes=4
php artisan test tests/Feature/AiPlatform --parallel --processes=4
./vendor/bin/pint
composer test
```

## Scenarios

Use a hotel with `country_code` `EG` unless the row says otherwise. Expected values are in
[contracts/api.md](contracts/api.md) and [data-model.md](data-model.md).

| # | Do | Expect |
| --- | --- | --- |
| 1 | Create a guest with `01121212122`, then post an inbound WhatsApp message from `201121212122` | Saved as `+201121212122`; the message is handled as that guest's, not `ignored` |
| 2 | Create guests with each accepted form of the number | One guest, one saved number |
| 3 | Create a guest with `+49 1512 3456789` | `+4915123456789` |
| 4 | Edit guest 3's name, sending the saved phone back | Saved, phone unchanged |
| 5 | Create a guest with `0112121` | `422` on `phone_number`; no guest |
| 6 | With no country on hotel or account, send `01121212122`, then `+201121212122` | `422` asking for the country code; then saved |
| 7 | With no country on the hotel but `EG` on the account, send `01121212122` | `+201121212122` |
| 8 | Create a reservation whose second guest has `0112121` | `422` on `guests.1.phone_number`; no reservation or guest left behind |
| 9 | Write an old number `0112121` straight into the database, then edit the guest's name | Saved; phone unchanged |
| 10 | Save a user as `01121212122` when another has `+201121212122` | `422`, already taken |
| 11 | Save the hotel phone as `16123`, then as `0221234567` | `16123`; then `+20221234567` |
| 12 | Import a row with a bad phone and an email, and one with only a bad phone | First imported with no phone and one phone warning; second fails |
| 13 | Search guests, stays and users for `01121212122` | The record is found each time |
| 14 | Give another hotel a guest with the same number, then repeat 2 and 13 | The other hotel's guest is never returned or changed |
| 15 | Ask the Admin AI tools to create and find a guest with `01121212122` | Full number saved and shown; guest found |
| 16 | Pair a device whose number the library calls invalid (`5215512345678`) | Pairing succeeds; the profile phone stays empty |
| 17 | Message from a number nobody has | Still `ignored` |
