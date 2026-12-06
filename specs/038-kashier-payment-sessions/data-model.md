# Data Model: Kashier Payment Sessions (spec 038)

There are no new tables. One migration adds two columns to spec 036's `payment_attempts`.
Everything else reuses spec 036 as it is.

## `payment_attempts` (extended)

| Column | Type | Notes |
| --- | --- | --- |
| `checkout_url` | `text`, nullable | Provider page for the attempt. Set right after the provider answers. Used to send the owner back to an open session (FR-002a). |
| `expires_at` | `timestampTz`, nullable | When the provider session closes (`CheckoutSession.expiresAt`). Null for drivers that don't say. |

New index: `(status, expires_at)`. The five-minute refresh job reads pending attempts by
expiry through it.

The existing `provider_session_id` holds Kashier's session id, which the status check uses.

### Status transitions (spec 036 enum, unchanged)

```text
pending ──(verified success: webhook or status check)──────────────▶ succeeded
pending ──(verified failure / reject)──────────────────────────────▶ failed
pending ──(expires_at + status_check_hours passed, no result)──────▶ abandoned
failed | abandoned ──(later verified success)──────────────────────▶ succeeded   (money was taken; spec 036)
succeeded ──(anything)─────────────────────────────────────────────▶ succeeded   (never undone, FR-015)
```

**Changed rule**: Starting a new checkout no longer abandons older pending attempts. They
stay `pending` until a result or the abandon window ends them (research R6).

### Open-session rule (FR-002a)

An order has an **open session** when it has a `pending` attempt with a non-null
`checkout_url` and `expires_at > now() + 2 min`. Starting a payment then returns that
attempt; it creates no new one. The lock is the existing `orders` row lock in
`startCheckout()`, so two clicks at once yield one session.

## `gateway_events` (spec 036, unchanged schema)

These rules are Kashier-specific:

- `provider` = `kashier`.
- `provider_event_id` = `"{event}:{transactionId}:{status}"`, unique with `provider`. A
  webhook delivered per session and from the dashboard, and a status-check result, all
  collapse to one row (FR-013, FR-014a).
- `payment_attempt_id` comes from `merchantOrderId` (our attempt id). `order_id` is resolved
  from that attempt.
- `payload` = Kashier's `data` object, with `card` reduced to `cardBrand` and `maskedCard`.
  It never includes keys or signature headers.
- `amount_minor` is converted from Kashier's decimal `amount` without floats.

## `payments` (spec 036, unchanged)

A Kashier payment has:

- `method` = `gateway`
- `provider` = `kashier`
- `reference` = Kashier `transactionId`
- `payment_attempt_id` = the attempt

## Configuration (not stored)

`config/billing.php` → `gateway.kashier.*` and `gateway.status_check_*`: see research R8.
Nothing is stored per account.
