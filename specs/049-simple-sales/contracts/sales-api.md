# Contract: Sales API

All routes use the normal tenant stack plus `feature:sales`, which answers `404` while the switch is
off. Bodies are `{ message, code, body }`. Writes answer `402` for a read-only account.

| Method and path | Permission | Purpose |
| --- | --- | --- |
| `GET /api/sales` | `sales.view` | List |
| `GET /api/sales/summary` | `sales.view` | Totals |
| `GET /api/sales/{sale}` | `sales.view` | Details |
| `POST /api/sales` | `sales.add` | Add by hand |
| `GET /api/sales/stay-options` | `sales.add` | Guests to choose from |
| `GET /api/sales/import/template` | `sales.add` | Download the template (file) |
| `POST /api/sales/import` | `sales.add` | Import |
| `POST /api/sales/{sale}/void` | `sales.void` | Void |
| `POST /api/booking/{booking}/pay` | `sales.add` and `bookings.view` | Mark as paid |

## Sale

```json
{
  "id": "uuid", "item": "Massage", "category": "activities",
  "amount": "40.00", "currency": "USD", "sold_at": "2026-12-25T14:30:00Z",
  "guest": { "id": "uuid", "name": "Sara Ali" },
  "room": { "id": "uuid", "room_number": "204" },
  "booking": { "id": "uuid", "reference": "DCB-4K2P" },
  "stay_id": "uuid", "receipt_number": null, "source": "manual",
  "created_by": { "id": "uuid", "name": "Omar" }, "created_at": "...",
  "voided": false, "voided_at": null, "voided_by": null, "void_reason": null
}
```

`guest`, `room`, `booking` and `voided_by` can be null.

## List and summary

Shared query: `from`, `to` (`YYYY-MM-DD`, hotel days, default this month), `category`,
`guest_id`, `no_guest=1`, `search` (item, receipt number, guest name).
List only: `voided` (`0` or `1`; both by default), `sort` (`sold_at`, `amount`; default `-sold_at`),
`page`, `per_page` (max 100). `guest_id` with `no_guest` is `422`.

Summary body; voided sales never count:

```json
{
  "from": "2026-12-01", "to": "2026-12-31",
  "currencies": [
    { "currency": "USD", "total": "7500.00", "count": 91,
      "categories": [ { "category": "activities", "total": "5100.00", "count": 60 } ] }
  ]
}
```

## Add a sale

`item`, `category`, `amount` required; `currency`, `sold_at`, `stay_id` optional. A `sold_at` without
an offset is hotel time. `201` with the sale. `422` when the amount is not above zero or has more
than two decimals, the time is in the future, or the stay is not this hotel's or does not cover
`sold_at`.

`stay-options` takes `search` and `sold_at` (default now) and returns at most 20
`{ stay_id, guest_name, room_number }`.

## Mark a booking as paid

`amount` (required when the booking has no expected value, otherwise defaults to it) and `sold_at`
(default now). `201` with the sale. `422` when the booking is pending, cancelled or included;
`409` when it is already paid. Another hotel's booking is `404`.

## Void

`reason` required, max 500. `200` with the sale; `409` when already voided.

## Import

Multipart `file` (`.xlsx`, `.xls`, `.csv`; 5 MB; 5,000 rows). Columns by header name:

| Column | Required | Format |
| --- | --- | --- |
| `receipt_number` | yes | unique in the hotel, max 100 |
| `item` | yes | max 255 |
| `category` | yes | one of the list, any letter case |
| `amount` | yes | `1200.50` or `1,200.50` |
| `time` | yes | date cell with a time, or `2026-12-25 14:30`, hotel time |
| `currency` | no | three letters; default the booking's, then the hotel's |
| `room_number` | no | must exist |
| `booking_code` | no | must exist and be payable |

A `booking_code` on a row decides the guest. Its currency must match the booking's if given.

- `200`: `{ "added": 200, "matched_to_guests": 185, "already_imported": 0 }`
- `422`, nothing saved: `{ "errors": [ { "row": 14, "column": "amount", "message": "..." } ] }`, every
  wrong row. `row` is the spreadsheet's row number. A missing column, empty file or too many rows gives
  one error with `row: null`.
- `409`: another import saved some of the same rows at that moment, or a booking was just paid. Nothing
  was saved; upload again.

## Changed

- **Booking** (list, detail and after changes), only while the switch is on: `paid` (boolean),
  `can_be_paid` (boolean), and `sale_id` for users with `sales.view`.
- **Hotel**: `transactions_enabled` becomes `sales_enabled`.
- **Conversion analytics**: `settlement_rate`, `settled_value` and `settled_value_by_currency` keep
  their names and count active sales only.
- **Permissions**: group `sales` replaces `transactions`; hidden from the role editor while off.
- **History**: `GET /api/history/sale/{id}` replaces `/history/transaction/{id}`.

## Removed

- `GET /api/transaction`, `GET /api/transaction/{id}`, `POST /api/transaction/import`,
  `POST /api/transaction/{id}/reverse`
- `transactions` on the booking, stay and guest bodies
- `FEATURE_TRANSACTIONS`, replaced by `FEATURE_SALES`
