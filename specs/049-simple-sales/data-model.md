# Data Model: Simple Sales

## `sales` (new)

Tenant-owned (`BelongsToHotel`), UUID key, no soft deletes.

| Column | Type | Rule |
| --- | --- | --- |
| `id` | uuid | |
| `hotel_id` | uuid | required |
| `item` | string 255 | required |
| `category` | string | `SaleCategory` |
| `amount` | decimal(12,2) | check: greater than 0 |
| `currency` | char(3) | defaults to the hotel's; a booking's sale uses the booking's |
| `sold_at` | timestamp (UTC) | not in the future |
| `stay_id` | uuid, null | null on delete |
| `guest_id` | uuid, null | from the stay or the booking; null on delete |
| `room_id` | uuid, null | the room at the time of sale; null on delete |
| `booking_id` | uuid, null | null on delete |
| `receipt_number` | string 100, null | imports only |
| `source` | string | `SaleSource` |
| `created_by_user_id` | uuid, null | null on delete |
| `voided_at` | timestamp, null | |
| `voided_by_user_id` | uuid, null | null on delete |
| `void_reason` | string 500, null | check: set exactly when `voided_at` is |
| `created_at`, `updated_at` | timestamps | |

**Indexes**

- Unique `(booking_id)` where `voided_at is null`: one active sale per booking.
- Unique `(hotel_id, receipt_number)`, voided rows included: a voided import does not come back.
- `(hotel_id, sold_at)`, `(guest_id)`.

**Model rules**: an update may only set the three void columns, once. A delete is refused.
`created` and `voided` are written to the event log.

## Enums

- `SaleCategory`: `activities`, `spa`, `restaurant`, `bar`, `room_service`, `shop`, `transport`, `laundry`, `other`
- `SaleSource`: `manual`, `booking`, `import`

## States

```text
active ──void(reason)──▶ voided   (final)
```

## Booking (changed)

- `activeSale()`: the sale with `voided_at` null. **Paid** means it exists.
- **Can be paid**: status `confirmed`, `realised` or `no_show`, charge model settles, not Paid.
- Status and payment never change each other. `linkSettlement()` is removed.

A booking's sale takes its `item`, guest, stay and currency from the booking and the category
`activities`. Its room is the stay's room at the time of sale, if the stay covers that moment.

## Removed

- Table `transactions`; `Transaction`, `TransactionSource`, `TransactionService`,
  `TransactionAttributionService`, `TransactionsImport`, and their requests, resource and policy.
- `transactions()` on `Hotel`, `Guest`, `Stay`, `Booking` and `Activity`.
- History type `transaction`, replaced by `sale`.

`EvidenceLevel` stays: bookings, recommendations and the event log use it.
