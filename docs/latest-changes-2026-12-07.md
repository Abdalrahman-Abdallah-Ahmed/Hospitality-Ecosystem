# Latest changes — 2026-12-07

## Kashier payment sessions (spec 038)

Kashier is the first real payment provider. Details: [payments-api-documentation.md](payments-api-documentation.md).

### Breaking: `POST /api/subscription/orders/{order}/pay` gives back an open page

Asking to pay an order that already has an open checkout page now answers `200` with that same page and `reused: true`, instead of opening a new page and abandoning the old one. A new page is opened (`201`, `reused: false`) only once the open one is 2 minutes from closing. Both answers carry `reused`.

### New: the page's language

`/pay` takes an optional `{ "lang": "ar" | "en" }` for the provider's page; without it, `Accept-Language` decides, else English.

### New: `GET /api/subscription/payment-attempts/{attempt}`

The return screen's single read: `status` (`pending`, `succeeded`, `failed`, `abandoned`), `failure_reason`, `order_paid`, and the open page while it takes tries (pending, or failed with tries left). Reading a pending attempt checks it with the provider first.

### Frontend: full-page redirect and a return screen

Send the owner to `checkout_url` with a full-page redirect (no iframe). The provider sends them back to `BILLING_GATEWAY_RETURN_URL?attempt=<id>`; poll the route above every 3 s for up to 60 s and show paid, failed (with a "try again" that opens `checkout_url` when set, else calls `/pay`), or "we are confirming your payment" (still pending after 60 s, or abandoned). Ignore any other query parameters on the return URL.
