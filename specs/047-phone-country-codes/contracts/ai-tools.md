# Contract: Admin AI tools

No tool is added or removed. The Guest Concierge has no tool that writes a phone number.

| Tool | Change |
| --- | --- |
| Create guest | A number that cannot be completed is refused and nothing is saved. The success and "already exists" answers show the saved number |
| Update guest | Same refusal. The answer shows the saved number, not the typed one |
| Create reservation | Same refusal for `guest_phone` and for each entry in `guests` |
| Update reservation | Same refusal for each entry in `guests` |
| Get guest, and any tool that takes a guest by phone | Finds the guest by local or full number |
| Get guests, bookings, reservations | The guest filter accepts a local or full number |

**Refusal**: the text from [api.md](api.md#errors), after "Not done:", and that nothing was changed.
The agent then asks the admin for the full number.

**Parameter description** for phone fields: pass the number exactly as the admin gave it; do not add
or guess a country code.
