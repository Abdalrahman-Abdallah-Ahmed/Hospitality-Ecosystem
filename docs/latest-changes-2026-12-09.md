# Latest changes — 2026-12-09

## Settings (spec 039)

One settings area for the hotel, the account and each user, with account defaults that hotels inherit. Details: [settings-api-documentation.md](settings-api-documentation.md).

### Breaking: hotel settings left `PUT /api/hotel/{id}`

These fields now answer `422` on `PUT`/`PATCH /api/hotel/{id}`, one error per field naming its new place. Change them with `PATCH /api/settings/hotel/{section}`, `{ "values": { … } }`:

| Field | Section |
| --- | --- |
| `branding`, `currency`, `timezone` | `general` |
| `ai_preferences`, `proactive_settings` | `ai_concierge` (`ai_preferences` is replaced by the persona fields; `proactive_settings` is the `proactive` field) |
| `guest_memories_enabled`, `inspection_required`, `housekeeping_team_id`, `cleaning_task_category_id`, `inspection_task_category_id`, `maintenance_team_id`, `maintenance_task_category_id` | `operations` |

`PUT /api/hotel/{id}` still changes the hotel's own record: name, slug, contact details, address, WhatsApp number.

### Breaking: `GET /api/hotel/{id}` and the hotel inside `GET /api/user`

`branding`, `ai_preferences` and `proactive_settings` are gone. Read them from `GET /api/settings/hotel/general` and `/ai_concierge`.

### Changed: who may change a hotel's settings

Each settings section has its own staff-role permissions (`general_settings.*`, `operations_settings.*`, `ai_concierge_settings.*`, `invoice_settings.*`, `voucher_settings.*`, `notification_settings.*`). Admins hold them all; employees only through a role. **A role can now grant guest memories on/off, inspection and proactive messaging**, which were admin-only. The role editor lists the new groups from `GET /api/permissions`.

### Changed: login with two-factor

`POST /api/login` can now answer `{ two_factor_required: true, challenge }` with no token, for users who turned two-factor on. Then call `POST /api/login/two-factor` with `{ challenge, code }`. When the owner requires two-factor for admins, an admin without it gets `two_factor_setup_required: true` and a token that only enrols; every other route answers `403` with `body.code = "two_factor_enrollment_required"`. Login also takes an optional `device_name`.

### Changed: notices follow each user's language

Staff notices are written in the user's language (`PATCH /api/settings/me`), else their home hotel's (`general.language`). `GET /api/user` adds `locale` and `locale_choice`.

### Changed: credit alert levels

The owner can choose up to three levels for the "credits used" notice (`credit_budget.alert_levels`); 80 % stays the default. The notice text names the level.

### New

- **Account defaults**: branding, language, AI concierge, invoice and notice settings set once by the owner, inherited by every hotel without its own value.
- **AI concierge**: persona and tone, reply languages, working hours with an after-hours message, a handoff team, and a **daily AI message cap** with a holding message; notices `ai_cap.near` and `ai_cap.reached`.
- **Credit budget**: the owner's monthly credit limit per hotel; notices `credit_limit.near` and `credit_limit.reached`.
- **Invoice** details, stored for later documents.
- **Vouchers**: send the voucher email automatically on confirmation; the default template per language.
- **Notice settings**: a hotel or the account turns notice kinds off and sets email defaults; each user sets quiet hours.
- **Security**: change password, see and end sessions, two-factor login with recovery codes, reset by an admin or the owner, and a login alert email from a new device.

### Frontend

1. Move every hotel-settings screen to `/api/settings/hotel/{section}`. Show each field's `source`, and a "use account value" reset that sends `reset: [field]`.
2. Use `permissions` from `GET /api/settings/hotel` to show or hide sections and to disable editing.
3. Add the account settings screens for the owner (read-only for other admins), including the credit budget and the two-factor rule.
4. Add the personal screens: language, quiet hours, email choices, password, sessions and two-factor (render `otpauth_uri` as a QR code; show the recovery codes once).
5. Handle the login answers above: the challenge step, and the enrol-only token.
