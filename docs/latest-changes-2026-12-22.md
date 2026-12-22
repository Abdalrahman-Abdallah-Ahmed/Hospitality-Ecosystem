# Latest changes: 2026-12-22

## Phone numbers are saved with their country code (spec 047)

A guest typed as `01121212122` was saved as typed, WhatsApp sent `201121212122`, the two did not match and the guest's message was ignored. Now every guest, staff user and hotel phone number is saved as `+` and the digits with its country code, or refused.

### Breaking changes

1. **A phone that cannot be completed is now `422`** on the field (`phone_number`, `phone`, `whatsapp_number`, `guests.{i}.phone_number`, `hotel.phone`, `hotel.whatsapp_number`). Before, any text was accepted. Two messages, in the signed-in user's language (English or Arabic), or the browser's at sign-up:
   - not valid: "This phone number is not valid. If it is from another country, start it with + and the country code."
   - no country to complete it with: "Start this phone number with + and the country code, because the hotel has no country set."
2. **The returned number can differ from the one sent.** `01121212122` comes back as `+201121212122`. Show what the API returns, not what was typed.
3. **Local numbers are completed with the hotel's country** (`country_code`), else its account's. A number of another country must start with `+` or `00`. A hotel and account with neither need the full number.
4. **A user's `phone_number` is unique by its digits**: `01121212122` is "already taken" when `+201121212122` exists.
5. **The reservation import drops a number it cannot complete** instead of keeping it as written. The guest is imported without a phone and the row carries `phone_country_unknown` or `phone_unrecognized`. A guest with no other identifier fails the row as before. A full number written without `+` at a hotel with no country is dropped too. An unspaced `+20…` cell in a CSV loses its `+` in the reader: write it with spaces, or set the hotel's country.
6. **Hotel `phone` may be a 3 to 6 digit hotline**, saved as typed. `whatsapp_number` may not.

### Not breaking

- `?search=` on guests, users and stays finds a phone typed locally or in full. `filter[phone_number]=` still matches only the saved form.
- `GET /api/check-paired?phone_number=` accepts a local number of the caller's hotel country. `POST /api/pair` is unchanged.
- The Admin AI saves and finds guests by local or full number and refuses what it cannot complete, saving nothing.
- Saving a record that holds an old incomplete number never fails because of it; it is completed the next time it is saved with a number.

### What the frontend must do

- Show the two `422` messages on the phone fields, and the returned number.
- A guest picker that filters in the browser by the typed text will not match `0112…` against `+20112…`. Ignore the leading `0`, or search on the server with `?search=`.
- Send `hotel.country_code` at sign-up when a hotel phone is local.

Docs: [guest](guest-api-documentation.md#phone-numbers), [reservations](reservations-api-documentation.md), [users](user-management-api-documentation.md), [hotel](hotel-api-documentation.md), [super admin](superadmin-accounts-api-documentation.md), [sign-up](register-api-update.md), [WhatsApp device](whatsapp-device-api-documentation.md).

## What happens to a booking after it is made (spec 048)

Hotels choose whether bookings made in chat are confirmed at once or by staff. Staff are told about them, guests are told what happens to their booking, and staff see which bookings an activity change affects.

### Breaking changes

1. **Bookings guests make in chat are now confirmed at once** when the activity is in the catalogue and places are free. Before, every one was `pending`. A hotel that wants to approve them sets `confirmation_mode` to `staff_approval`.
2. **`guest_notice_*` stays `null` on cancellation request tasks.** Whether the guest was told is in the booking's `guest_update`.
3. **`DELETE /api/activity/{id}` returns `{ "affected_bookings": … }`**; its body was `null`.
4. **The answer to a cancellation request goes out on every channel that is on**, WhatsApp and email. Before, email was used only when WhatsApp could not be.

### Added

- **Settings section `bookings`** (hotel only): `confirmation_mode`, `guest_whatsapp_updates`, `guest_email_updates`, with permissions `booking_settings.view` and `booking_settings.update`.
- **On every booking**: `awaiting_approval`, `approval_requested_at` and `guest_update`.
- **`GET /api/booking?awaiting_approval=1`**, also on the export.
- **`guest_note`** when cancelling a booking or approving a cancellation request. The guest reads it; `reason` stays internal.
- **`affected_bookings`** after an activity is closed, deactivated, deleted or given less capacity.
- **Notices** `booking.approval_needed` (with `reminder: true` on the one reminder) and `booking.concierge_confirmed`, linking to `bookings`.
- **`email_from_chat`** on guests: such an address never identifies the guest and gets no automatic reservation voucher. Also **`booking_id`** on tasks.

### What the frontend must do

- Add a Bookings section to the hotel settings.
- Show waiting bookings (filter and badge), and "Guest not told" with its reason.
- When cancelling or declining, offer a separate note and say clearly that the guest will read it.
- Show `affected_bookings` after an activity is changed or deleted.
- On cancellation request tasks, show the booking's `guest_update` instead of `guest_notice_*`.
- Hide "Book" on recommendations of a cancelled or no-show reservation: such a booking is always refused.

Docs: [bookings](booking-entity-documentation.md), [activities](activity-api-documentation.md), [settings](settings-api-documentation.md#bookings), [notifications](notifications-api-documentation.md), [guests](guest-api-documentation.md), [permissions](staff-roles-api-documentation.md).
