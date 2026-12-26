# Latest changes: 2026-12-26

## Reservation payments (spec 051)

Staff record what guests pay for a reservation, in parts, as sales in a new `rooms` category.
Everything is behind `FEATURE_SALES`, which stays **off by default**. There is no breaking change.

### New

- `POST /api/reservation/{id}/payments` (`sales.add` and `reservations.view`).
- Reservations carry `payment` (`status`, `paid`, `left`, `can_be_paid`), and the detail carries
  `payments` for users with `sales.view`.
- Sales carry `reservation` (`id`, `code`) or null; `category` can be `rooms` and `source`
  `reservation`.

### Changed

- `POST /api/sales` and the sales import refuse the category `rooms`.
- A reservation's `currency` cannot change while it has a payment that is not voided (`422`).

### Deploy

One migration adds `sales.reservation_id`.

See [sales-api-documentation.md](sales-api-documentation.md) and
[reservations-api-documentation.md](reservations-api-documentation.md#payments).

## Sales are always on

The `FEATURE_SALES` setting is removed. This replaces the "off by default" notes above and in
`latest-changes-2026-12-25.md`.

- Every hotel has the `/api/sales` endpoints, the two payment endpoints, payment fields on
  bookings and reservations, settlement figures, and the `sales` permission group.
- **Breaking:** `sales_enabled` is removed from the hotel. A client that hides Sales unless it is
  `true` must stop reading it before this is deployed.
- Deploy: `FEATURE_SALES` can be removed from the environment; rebuild the config and route caches.

## Dashboard: money received today

- **Breaking:** `GET /api/dashboard` no longer returns `room_revenue_today`. It was the full agreed
  value of every stay in house, so a partly paid reservation showed its whole total.
- New: `received_today`, a list of `{ currency, amount }` with the sales received today, or `null`
  for a user without `sales.view`.
- The AI advisor's dashboard report no longer gives `room_revenue_today` and gets no replacement: it
  never reads sales.
- Deploy the frontend first: the old one shows "—" on that card when `room_revenue_today` is missing.
