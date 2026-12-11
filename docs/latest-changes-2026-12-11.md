# Latest changes — 2026-12-11

## WhatsApp: a paired admin is answered right after pairing

No breaking changes. Details: [whatsapp-device-api-documentation.md](whatsapp-device-api-documentation.md).

- **Recognition by device.** An admin with an active paired device is recognised by that device's number, even when their profile `phone_number` is empty or different. Before, their messages after pairing were stored as `ignored` and got no reply.
- **Profile phone filled at pairing.** When the user's profile has no `phone_number`, pairing saves the paired number there as `+<digits>`. An existing number is never changed. The profile screen may now show a phone number the user didn't type.
