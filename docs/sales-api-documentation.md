# Sales API Documentation

> **Language (spec 053):** `message` and `errors` follow the `X-Locale` header; codes and data never change. See [localization.md](localization.md).

What guests bought and how much the hotel received (spec 049). A **sale** is one amount of
money the hotel received. The platform records it; it never collects money itself.

- Staff add a sale by hand, mark a booking as paid, record a payment on a reservation, or import a
  file from the hotel's POS.
- A sale is **never edited or deleted**. A mistake is **voided** with a reason: it stays in the
  list and counts nowhere.
- A booking is **paid** when it has a sale that is not voided. It has one at most. Payment never
  changes the booking's status, and the status never adds or voids a sale.

These endpoints replaced `/api/transaction` on 2026-12-25; see
[latest-changes-2026-12-25.md](latest-changes-2026-12-25.md).

> **Super admins:** a super admin's own token gets `403` on every endpoint here. They reach a hotel
> only through an [impersonation session](superadmin-impersonation-api-documentation.md).

## Availability

Sales are on for every hotel; who can use them is decided by the `sales.*` permissions.

## Endpoints

| Method and path | Permission |
| --- | --- |
| `GET /api/sales` | `sales.view` |
| `GET /api/sales/summary` | `sales.view` |
| `GET /api/sales/{id}` | `sales.view` |
| `POST /api/sales` | `sales.add` |
| `GET /api/sales/stay-options` | `sales.add` |
| `POST /api/booking/{id}/pay` | `sales.add` and `bookings.view` |
| `POST /api/reservation/{id}/payments` | `sales.add` and `reservations.view` |
| `GET /api/sales/import/template` | `sales.add` |
| `POST /api/sales/import` | `sales.add` |
| `POST /api/sales/{id}/void` | `sales.void` |

Always the hotel the request works in. Another hotel's sale or booking is `404`. A
[read-only account](subscriptions-api-documentation.md) can view but gets `402` on every write.
Employees without a staff role have none of these permissions.

## The sale

```json
{
  "id": "0199…", "item": "Massage", "category": "activities",
  "amount": "40.00", "currency": "USD", "covered_amount": null, "covered_currency": null,
  "sold_at": "2026-12-25T12:30:00.000000Z",
  "guest": { "id": "0199…", "name": "Sara Ali" },
  "room": { "id": "0199…", "room_number": "204" },
  "booking": { "id": "0199…", "reference": "DCB-4K2P" },
  "reservation": null,
  "stay_id": "0199…", "receipt_number": null, "source": "manual",
  "created_by": { "id": "0199…", "name": "Omar" }, "created_at": "2026-12-25T12:31:04.000000Z",
  "voided": false, "voided_at": null, "voided_by": null, "void_reason": null
}
```

- `category`: `activities` (anything the hotel offers as an activity: spa, trips, transfers),
  `food_drinks` (everyday restaurant, bar and room service), `other` (shop, laundry and the rest) or
  `rooms` (a [reservation payment](#record-a-reservation-payment); never typed or imported).
- `source`: `manual`, `booking`, `import`, `reservation`.
- `reservation` is set on a room payment, for a deleted reservation too:
  `{ "id": "…", "code": "RES-0042", "rooms": [{ "id": "…", "room_number": "204" }] }`.
  `rooms` are the rooms the reservation has **now**, each once, without cancelled lines. It is always
  an array: `[]` while no room is assigned, and once the whole reservation is cancelled.
- `guest`, `room`, `booking`, `reservation`, `created_by` and `voided_by` can be null, and so can `guest.name`.
- `room` is the room the guest had **at the time of sale**, even if they moved later. It is always null
  on a room payment; show `reservation.rooms` there.

## List and totals

`GET /api/sales` is paginated. `GET /api/sales/summary` takes the same filters, so its totals always
match the listed sales that are not voided.

| Query | Meaning |
| --- | --- |
| `from`, `to` | `YYYY-MM-DD`, hotel days, both included. Default: this month |
| `category` | one category |
| `guest_id` or `no_guest=1` | one guest, or sales with no guest; not both |
| `search` | item, receipt number or guest name; a room payment's item holds the reservation code |
| `voided` | list only: `0` or `1`; both when left out |
| `sort` | list only: `sold_at`, `amount`, `-` first for descending. Default `-sold_at` |
| `page`, `per_page` | list only; at most 100 |

```json
{
  "from": "2026-12-01", "to": "2026-12-31",
  "currencies": [
    { "currency": "USD", "total": "7500.00", "count": 91,
      "categories": [
        { "category": "activities", "total": "5100.00", "count": 60 },
        { "category": "food_drinks", "total": "2400.00", "count": 31 }
      ] }
  ]
}
```

Currencies are never added together. `currencies` is empty when nothing was sold.

## Add a sale

`POST /api/sales` → `201` with the sale.

| Field | Rule |
| --- | --- |
| `item` | required, max 255 |
| `category` | required; `rooms` is refused: "Record room payments on the reservation, with Mark as paid." |
| `amount` | required, above 0, at most two decimals |
| `currency` | one of the hotel's [`currencies`](hotel-api-documentation.md#currencies); the hotel's own by default |
| `sold_at` | default now; hotel time when it has no offset; not in the future |
| `stay_id` | the guest; must have been staying at `sold_at` |

`GET /api/sales/stay-options?search=&sold_at=` lists the guests to choose from: those in the house at
`sold_at` (default now), by name or room number, at most 20:
`[{ "stay_id": "…", "guest_name": "Sara Ali", "room_number": "204" }]`.

## Mark a booking as paid

`POST /api/booking/{id}/pay` with an optional `amount` (the booking's `expected_value` by default,
required when it has none) and `sold_at` → `201` with the sale, in category `activities` and the
booking's currency.

- `422`: the booking is pending, cancelled or `included`.
- `409`: it is already paid.

A paid booking that is cancelled later stays paid, because the money was received. If it was given
back, void the sale.

## Record a reservation payment

A reservation can be paid in parts: a deposit now and the rest later. Each payment is one sale in
category `rooms`, for the primary guest, in the reservation's currency, with the item
"Reservation {code}".

`POST /api/reservation/{id}/payments` → `201` with the sale.

| Field | Rule |
| --- | --- |
| `currency` | what the money was received in; the reservation's by default, or one of the hotel's currencies |
| `amount` | received, in `currency`; above 0, at most two decimals. In the reservation's currency it defaults to what is left |
| `covered_amount` | how much of the reservation it covers, in the reservation's currency. **Required** when `currency` differs, **refused** when it does not |
| `sold_at` | default now; hotel time when it has no offset; not in the future |

Nothing is converted: staff say both amounts. For example
`{ "currency": "EGP", "amount": "15000", "covered_amount": "300" }` leaves 300 of a 600 USD
reservation, and Sales totals count 15,000 EGP. A room sale always carries `covered_amount` and
`covered_currency`; in one currency they equal `amount` and `currency`.

- `422` on `covered_amount`, or on `amount` in the reservation's currency: more than what is left
  ("Only 300.00 USD is left to pay.").
- `422`: an amount is missing, the currency is not one of the hotel's, or the reservation is
  cancelled. Every other status can be paid, and paying changes none.
- `409`: nothing is left to pay.

A booking is paid only in its own currency.

To correct a payment, void its sale. Cancelling or deleting a reservation keeps its payments, because
the money was received. See the [balance on a reservation](reservations-api-documentation.md#payments).

## Void a sale

`POST /api/sales/{id}/void` with `reason` (required, max 500) → `200` with the sale; `409` when it is
already voided. There is no undo: add the correct sale instead. A voided booking payment lets the
booking be paid again.

## Import

Download `GET /api/sales/import/template` (`.xlsx`), fill it in, and send it as `file` to
`POST /api/sales/import` (`.xlsx`, `.xls` or `.csv`, 5 MB, 5,000 rows).

| Column | Required | Format |
| --- | --- | --- |
| `receipt_number` | yes | max 100; a number already imported is skipped |
| `item` | yes | max 255 |
| `category` | yes | `activities`, `food_drinks` or `other`; `rooms` is refused |
| `amount` | yes | `1200.50` or `1,200.50` |
| `time` | yes | `2026-12-25 14:30` in hotel time, or a date cell with a time |
| `currency` | no | the booking's, then the hotel's; otherwise one of the hotel's currencies |
| `room_number` | no | must exist; the guest who was there then gets the sale |
| `booking_code` | no | pays that booking; decides the guest |

**Arabic (spec 053):** with `X-Locale: ar` the template has Arabic headings and help, right to left. An import reads both
languages whatever the header, also mixed in one file: headings, categories (`المأكولات والمشروبات` = `food_drinks`) and
Arabic digits. `message` follows `X-Locale`; `column` stays the code.

All rows are saved, or none:

```json
HTTP 200
{ "body": { "added": 200, "matched_to_guests": 185, "already_imported": 0 } }

HTTP 422
{ "body": { "errors": [ { "row": 14, "column": "amount", "message": "The amount must be above zero and written like 1200.50 or 1,200.50." } ] } }
```

- `row` is the row number in the spreadsheet; null when the problem is the file itself.
- A file that is not a spreadsheet at all gets the usual `422` with `errors.file`.
- `409`: something in the file was added or paid by someone else at that moment. Nothing was saved;
  upload it again.
- A room that was empty, or that fits more than one stay, gives a sale with no guest.
- **A booking marked as paid at the desk that is also in the file is counted twice unless its row has
  the booking code**, which makes the row an error. Leave such sales out of the file.

## Audit and usage

Adding and voiding are in the sale's history (`GET /api/history/sale/{id}`). An import writes one
`hotel.sales_imported` event with its counts, and one usage event with the number of sales added.
