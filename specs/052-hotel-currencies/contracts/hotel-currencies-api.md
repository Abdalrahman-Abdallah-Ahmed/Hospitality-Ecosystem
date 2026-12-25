# Contract: Hotel Currencies API

## New

`GET /api/currencies` (API key only): `body` is `["AED", "AFN", …]`.

## Settings and hotel

- General settings gain `accepted_currencies` (array of codes, hotel level). `currency`,
  `accepted_currencies` and the account's `default_currency` must be real codes: `422`.
- Hotel bodies, the employee's short one included, gain `"currencies": ["EGP", "USD"]`, hotel currency first.

## Reservations and sales

- `currency` not in the hotel's list: `422` on `currency`, "GBP is not one of this hotel's currencies. Add it in Settings." A record's own currency is always accepted. Import rows report the same.
- A reservation created without one gets the hotel currency.

## Reservation payment

`POST /api/reservation/{id}/payments`

| Field | Rule |
| --- | --- |
| `currency` | default the reservation's |
| `amount` | received, in `currency`. Default: what is left, same currency only |
| `covered_amount` | in the reservation's currency. Required when `currency` differs; refused when it does not |

Over the limit: `422` on the field that was limited (`covered_amount`, or `amount`).
Sales gain `covered_amount` and `covered_currency` (null unless `category` is `rooms`).

## Breaking

- `currency` is refused (`422`) on activity create and update and on booking create.
- Dashboard: `"booking_value_today": [{ "currency": "EGP", "amount": "5000.00" }, …]`, and the same for `room_revenue_today`.
- Unknown three-letter codes that used to be accepted are refused.
