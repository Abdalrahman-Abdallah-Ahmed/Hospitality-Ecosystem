# Contract: Reservation Payments API

Same stack and switch as [spec 049's contract](../../049-simple-sales/contracts/sales-api.md): `404`
while sales are off, `402` on writes for a read-only account.

## Record a payment

`POST /api/reservation/{reservation}/payments`, with `sales.add` and `reservations.view`.

| Field | Rule |
| --- | --- |
| `amount` | above 0, at most two decimals. Default: what is left. Required when the reservation has no value |
| `sold_at` | default now; hotel time without an offset; not in the future |

- `201`: the sale, as in `GET /api/sales/{id}`.
- `422` on `amount`: more than what is left ("Only 400.00 USD is left to pay."), or missing when there is no value.
- `422`: the reservation is cancelled.
- `409`: nothing is left to pay.
- `404`: another hotel's reservation.

To correct a payment, void its sale: `POST /api/sales/{sale}/void`.

## Reservation (additive)

On the list, the detail, and the answer to create, update, check-in, check-out and no-show, only
while sales are on. Absent on reservations nested in other records.

```json
"payment": { "status": "partly_paid", "paid": "200.00", "left": "400.00", "can_be_paid": true }
```

`left` is null when the reservation has no value. The currency is the reservation's.

On the detail only, for users with `sales.view`, `payments`: its sales, newest first, voided ones
included.

`PATCH /api/reservation/{id}` answers `422` on `currency` when it differs and a payment that is not
voided exists.

## Sale (additive)

- `"reservation": { "id": "uuid", "code": "RES-0042" }` or null.
- `category` can be `rooms`, and `source` can be `reservation`.
- `GET /api/sales` and `/summary` accept `category=rooms`. `search` also matches the item, so a reservation code finds its payments.
- `POST /api/sales` and the import refuse `rooms`: "Record room payments on the reservation, with Mark as paid."
