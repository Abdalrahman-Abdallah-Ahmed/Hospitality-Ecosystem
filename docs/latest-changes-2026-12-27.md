# Latest changes: 2026-12-27

## Hotel currencies (spec 052)

A hotel sets its currency and the other ones it takes once, in General settings, and nothing else
accepts a made-up or unlisted currency. A reservation can be paid in another currency. Nothing is
converted, and no total adds two currencies together.

### Breaking changes

1. **Activities and bookings** refuse `currency` (`422`).
2. **Dashboard** `booking_value_today` and `room_revenue_today` are lists of `{ currency, amount }`.
3. **Currency codes** must be real ISO 4217 ones, and on reservations and sales one of the hotel's.

### New

- `GET /api/currencies` (API key only).
- General settings: `accepted_currencies`. Hotel bodies: `currencies`.
- `POST /api/reservation/{id}/payments` takes `currency` and `covered_amount`; sales carry
  `covered_amount` and `covered_currency`.

### Fixed

- A reservation saved without a currency got USD at any hotel; it now gets the hotel's.

### Deploy

One migration adds `hotels.accepted_currencies` and two `sales` columns. There is no backfill: it
fails on a database that already holds room payments, so rebuild a development one
(`php artisan migrate:fresh --seed`).
