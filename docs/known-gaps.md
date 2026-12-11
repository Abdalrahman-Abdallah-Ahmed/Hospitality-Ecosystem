# Known gaps

Problems found and agreed but not yet fixed. Remove an entry once it ships.

## WhatsApp: a paired admin is ignored when their profile phone differs

Found 2026-12-09 on the live server.

**Symptom.** An admin pairs their WhatsApp number and gets the "You're all set!"
reply. Every message they send afterwards gets no answer, and the
`whatsapp_inbound_messages` row is stored as `ignored`.

**Cause.** Pairing and recognition look at different records:

- Pairing (`WhatsAppController::pairDevice()`) creates a `whatsapp_devices` row
  with the WhatsApp number. It never touches `users.phone_number`.
- Recognition (`SenderRecognitionService::resolve()`) finds an admin only by
  `users.phone_number`, compared by digits. The device is used only to set
  `devicePaired` after the user has already been found.

So when an admin's profile has no phone number, or a different one, the sender
resolves to `UNKNOWN` and the webhook ignores the message (SPEC-007 Q3). The
registration form doesn't ask for a phone number, so this is the normal case
for a new admin.

**Agreed fix (both parts):**

1. **Recognise by device first.** In `SenderRecognitionService::resolve()`, look
   up an `active` `WhatsAppDevice` by digits (`PhoneNumber::DIGITS_SQL`). If its
   user is an admin, return `ADMIN` with `devicePaired: true` and
   `hotelId: $user->hotel?->id`. Otherwise fall back to the current
   `users.phone_number` lookup. An inactive device falls through to that lookup
   too.
2. **Fill an empty profile phone at pairing.** In `pairDevice()`, when the
   user's `phone_number` is empty, set it to `'+'.$digits`. Never overwrite an
   existing number. Skip the fill, without failing the pairing, when another
   user already holds those digits, because `users.phone_number` is unique.

**Keep as is:** recognition stays admin-only (employees still aren't
recognised), and the unpaired-admin reply (`NOT_PAIRED_REPLY`) doesn't change.

**Tests** (`tests/Feature/Concierge/`):

- `SenderRecognitionServiceTest`: an admin with no `phone_number` and an active
  device resolves as a paired admin, and so does an admin with a different
  `phone_number`. An inactive device with no phone match stays `UNKNOWN`. An
  employee's device isn't recognised.
- `WhatsAppDeviceTest`: pairing fills an empty `phone_number`, keeps an
  existing one, and still pairs when another user holds the number.
- `WhatsAppWebhookTest`: pair by message, then send a message, and the row is
  not `ignored`.

**Docs:** add a line to the WhatsApp pairing section of the API docs and to that
day's `latest-changes-<date>.md`.

**Workaround until then:** set the admin's `phone_number` to the WhatsApp number
(`+201151793758` style) from the profile, or on the server:

```bash
php artisan tinker --execute="App\Models\User::where('email','you@example.com')->update(['phone_number'=>'+201151793758']);"
```
