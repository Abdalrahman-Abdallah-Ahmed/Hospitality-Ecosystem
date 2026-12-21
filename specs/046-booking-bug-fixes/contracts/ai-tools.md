# Contract: AI Tools

No tool is added or removed. Every rule below is enforced in code, not by the prompt.

| Tool | Change |
|---|---|
| `CreateBookingTool` (Concierge) | `pax` required. An unknown `activity_id` is refused even with an `item_name`. An `item_name` equal to a catalogue activity is refused, with that activity's id. A passed start time is always refused |
| `CreateActivityBookingTool` (Admin AI) | `pax` required. A passed start time is accepted while its window is open. The reservation must include the guest |
| `UpdateBookingStatusTool` | Attended and no-show refused before the booking's date |
| `CreateActivityTool` | Optional `price_basis`, default `per_person`. The price description no longer says "per guest" |
| `GetActivitiesTool`, `GetRecommendationsTool` | Each price comes with `price_basis` |
| `GetOwnBookingsTool`, `GetBookingsTool` | The booking's `total_price` (was `price` for the Concierge) comes with `unit_price`, `price_basis` and how it is paid, so an included activity is never quoted as a charge |
| `CancelReservationTool`, `NoShowTool`, `CheckOutTool` | The confirmation names the bookings that will be cancelled and the prepaid ones kept (English and Arabic). The result lists them |
| `NoShowTool` (undo), `UpdateReservationTool` | The result lists bookings needing attention |

Refusals say that nothing was booked or changed, and what to do next, for example:

- "No booking was made. Ask the guest how many people are coming."
- "That activity id is not in this hotel's catalogue. No booking was made. Look it up again with
  the activities tool."

Prompt: `RequestsBookingsEscalation` adds the number of people to what must be settled before the
booking tool is called.
