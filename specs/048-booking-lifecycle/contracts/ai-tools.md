# Contract: AI Tools

## Guest Concierge

### `CreateBookingTool` (changed)

Inputs are unchanged. It no longer chooses a status. The answer depends on the saved booking:

| Saved as | The model is told |
|---|---|
| confirmed | The booking is confirmed; give the guest the reference |
| waiting | The booking is recorded but **not confirmed**: staff will confirm it, and the guest will be told if a channel can reach them. Never call it confirmed. Give the reference |

It adds one line suggesting an email address, for updates about the booking, only when email
updates are on, the guest has none, and it was not suggested in the last 24 hours. The line says
the booking stands whatever the guest answers.

### `SaveGuestEmailTool` (new, writes, audited)

| Input | Rule |
|---|---|
| `email` | required, a valid address, at most 255 characters |

- Offered only when email updates are on and the guest has no address on file.
- Saves to the guest in this chat only. There is no guest input.
- Refuses when an address is already on file, checked again on the locked row.
- An invalid address saves nothing and says so; the booking is not mentioned as at risk.
- Never says whether the address is known at the hotel.
- Sets `email_from_chat`, so the address does not identify the guest (research R11).

### `GetOwnBookingsTool` (changed)

Each booking adds `awaiting_approval`, the same name as in the API.

### `RequestBookingCancellationTool` (unchanged)

The concierge still cannot cancel, confirm or move a booking.

### Prompt

`RequestsBookingsEscalation` gains two rules: a booking that waits for staff is never described as
confirmed; ask for an email address only when the booking tool suggests it, once, and never as a
condition.

## Admin AI

### `UpdateBookingStatusTool`, `DecideBookingCancellationTool` (changed)

`guest_note`: optional, only when cancelling or approving a cancellation. The description says the
guest will read it and that `reason` is internal. The confirmation shown to the admin includes the
note, in English and Arabic.

There is no tool that changes an activity or moves a booking, so nothing else changes.

## Tests that name tools

`tests/Inventory/ai_tools.php` and `AiToolInventoryTest` must accept the new tool. It returns no
contact field, so it needs no `pii_fields` entry.
