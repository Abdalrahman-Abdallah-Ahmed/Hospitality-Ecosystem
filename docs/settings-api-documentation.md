# Settings API Documentation

Spec 039. One settings area at three levels:

| Level | Who reads | Who changes | Where |
| --- | --- | --- | --- |
| Hotel | Users with the section's `*.view` permission (admins hold all) | Users with the section's `*.update` permission | `/api/settings/hotel` |
| Account | The account's admins | The account owner only | `/api/settings/account` |
| Personal | The user | The user | `/api/settings/me`, `/api/user/...` |

All endpoints sit under `/api`, behind the usual hotel route stack. Every body is `{ message, code, body }`.

The hotel routes act on **the hotel the request works in**: the `X-Hotel-Id` header, or the user's default hotel (spec 025). No hotel id is ever taken from the path or the body. The account routes act on that hotel's account.

## Sections

| Section | Levels | Fields |
| --- | --- | --- |
| `general` | account, hotel | `branding` (`primary_color`, `secondary_color`, `logo_path`), `language` (`en`/`ar`, the default language of staff notices); hotel only: `currency`, `accepted_currencies`, `timezone`; account only: `default_currency`, `default_timezone` |
| `operations` | hotel | `housekeeping_team_id`, `cleaning_task_category_id`, `inspection_task_category_id`, `maintenance_team_id`, `maintenance_task_category_id`, `inspection_required`, `guest_memories_enabled` |
| `ai_concierge` | account, hotel | `assistant_name`, `tone`, `greeting`, `sign_off`, `reply_languages`, `working_hours`, `after_hours_message`, `cap_holding_message`, `daily_message_cap`, `proactive`; hotel only: `handoff_team_id` |
| `bookings` | hotel | `confirmation_mode`, `guest_whatsapp_updates`, `guest_email_updates` |
| `invoice` | account, hotel | `number_prefix`, `legal_name`, `tax_id`, `footer_text`, `logo_path`; hotel only: `next_number` |
| `vouchers` | hotel | `auto_send_on_confirmation`, `default_templates` |
| `notifications` | account, hotel | `kinds` |
| `credit_budget` | account | `hotel_limits`, `alert_levels` |
| `security` | account | `require_two_factor_for_admins` |

A section that does not exist at a level answers `404` (for example `GET /api/settings/hotel/credit_budget`).

## The field envelope

Every field comes back as:

```json
"tone": { "value": "formal", "source": "hotel", "account_value": "friendly" }
```

| Key | Meaning |
| --- | --- |
| `value` | What applies now |
| `source` | `hotel` (set by the hotel), `account` (inherited from the account), or `default` (the platform default) |
| `account_value` | Hotel level, inheritable fields only: the value the hotel would get on reset (the account's, or the default) |

A hotel-only field (`currency`, `timezone`, the operations fields, `handoff_team_id`, `next_number`, `auto_send_on_confirmation`) has `source: "hotel"`, or `default` when never set, and no `account_value`. Changing an account value changes every hotel that has no value of its own, and no other.

`accepted_currencies` (spec 052) is a list of the other currencies the hotel takes money in, `[]`
by default; the hotel's own `currency` is dropped from it on save. `currency`, `accepted_currencies`
and `default_currency` must be codes from [`GET /api/currencies`](hotel-api-documentation.md#currencies).
`currency` and `timezone` are always the hotel's own. The account's `default_currency` and `default_timezone` only pre-fill a hotel when it is created; changing them never changes an existing hotel.

## Hotel level

### `GET /settings/hotel`

Every section the caller may view, and what they may do in each section:

```json
{
  "sections": { "operations": { "inspection_required": { "value": false, "source": "hotel" } } },
  "permissions": {
    "general": { "view": false, "update": false },
    "operations": { "view": true, "update": false }
  }
}
```

The response is `403` when the caller may view no section.

### `GET /settings/hotel/{section}`

The section's fields, in the envelope. `403` without `<section>_settings.view`.

Some sections add read-only keys:

| Section | Extra keys |
| --- | --- |
| `ai_concierge` | `usage: { ai_messages_today, daily_message_cap }`; `handoff_team_missing` (true when the handoff team was deleted or switched off) |
| `vouchers` | `default_templates: { value: { en: id\|null, ar: id\|null }, source: "hotel" }` |
| `notifications` | `kinds`: a list, see [Notifications](#notifications) |

### `PATCH /settings/hotel/{section}`

```json
{ "values": { "tone": "formal", "daily_message_cap": 50 }, "reset": ["greeting"] }
```

- `values` sets fields. An object field (`branding`, `proactive`, `kinds`) is **merged** over what applies: send only the keys you change.
- `reset` removes the hotel's own value, so the account's (or the default) applies again. It takes a field key, or a dotted key inside an object field: `proactive.quiet_hours`, `kinds.task.completed`.
- The answer is the updated section. Every change is recorded in the event log as `settings_updated` (an account-wide one once for each hotel of the account, *since 2026-12-25*), with each changed field's `from` and `to`, the voucher section's `default_templates` included.

| Status | When |
| --- | --- |
| `403` | The caller lacks `<section>_settings.update` |
| `403` | Operations: a team or task category of another hotel (unchanged from before) |
| `422` | Unknown field; a field failing its rules; one field both set and reset; a reset of a hotel-only field; a mandatory notice turned off |
| `422` | Operations: an inactive team, or a category outside its team |
| `402` | The account is read-only (unpaid) |

### Logos: `POST|DELETE /settings/{level}/{section}/logo`

`level` is `hotel` or `account`; `section` is `general` (the branding logo) or `invoice`.

- `POST` takes multipart `logo`: png, jpg or webp, at most 2 MB, at least 200 px on each side. It stores the file privately and sets `logo_path`.
- `DELETE` removes the file and the value.
- Both need the section's update permission at hotel level, or the owner at account level.
- `logo_path` cannot be sent in a `PATCH` (`422`).

## Account level

| Method | Path | Notes |
| --- | --- | --- |
| GET | `/settings/account` | `{ sections, can_update }`. Admins of the account and the owner. `403` for employees |
| GET | `/settings/account/{section}` | One section |
| PATCH | `/settings/account/{section}` | The owner only (`403` for anyone else). Same body as the hotel level |
| PATCH | `/settings/account/security` | The owner only; refused during a support session |

### Credit budget

```json
{
  "hotel_limits": { "value": { "<hotel id>": 1000 }, "source": "account" },
  "alert_levels": { "value": [50, 90], "source": "account" },
  "hotels": [{ "hotel_id": "…", "hotel_name": "Sea View", "limit": 1000, "used": 640 }],
  "period_started_at": "2026-12-01T00:00:00+00:00"
}
```

- `PATCH` sends `values.hotel_limits` as `{ "<hotel id>": credits }`, merged over the stored limits. `null` removes a hotel's limit; a hotel of another account, or a key that is not a hotel id, is `422`.
- `alert_levels`: one to three distinct whole percentages from 1 to 99. With none set, the owner is told at 80 %. Running out is always told.
- An admin other than the owner sees only the hotels they reach, in both `hotel_limits` and `hotels`.

At a hotel's limit, until the period changes or the owner raises it:

- That hotel's AI stops: guests get the hotel's holding message and are handed to staff, proactive messages are skipped (`hotel_credit_limit`), and its advisor, insights, recommendations and knowledge indexing are refused.
- The account's other hotels keep working.
- The hotel's admins and the owner are told at 80 % of the limit (`credit_limit.near`) and at the limit (`credit_limit.reached`), once per period.

## AI concierge

| Field | Rules | Default |
| --- | --- | --- |
| `assistant_name` | text, at most 60 | none |
| `tone` | `formal` or `friendly` | `friendly` |
| `greeting`, `sign_off` | text, at most 300 | none |
| `reply_languages` | non-empty list of `en`/`ar`; the first is the fallback | `["en", "ar"]` |
| `working_hours` | `null`, or `{ days: [1–7, Monday = 1], start: "HH:MM", end: "HH:MM" }` | `null` (staff always there) |
| `after_hours_message`, `cap_holding_message` | text, at most 500 | platform text in the guest's language |
| `handoff_team_id` | one of the hotel's active teams; hotel only | none |
| `daily_message_cap` | whole number ≥ 1, or `null` for no limit | `null` |
| `proactive` | the proactive messaging settings, as before (SPEC-073) | proactive off |

Behavior:

- **Working hours**: the concierge answers at all hours. Working hours only say when staff are there. A guest handed to staff out of hours is given the after-hours message, and every escalation goes to the handoff team.
- **Daily message cap**: it counts the concierge's replies to guests (one per reply, however WhatsApp splits it) and proactive messages, in the hotel's local day. Admin advisor messages don't count.
- **At 80 % of the cap**: the hotel's admins and the owner get `ai_cap.near`.
- **At the cap**:
  - A guest's message gets the hotel's holding message (once per conversation per day) and is handed to staff, with no AI call and no credits.
  - Proactive messages wait for the next day (`hotel_daily_cap`).
  - The admins and the owner get `ai_cap.reached`.
- **Over the cap**: replies already in progress when the cap is reached still finish, so a busy day can go over by a few.

## Bookings

*Added 2026-12-22 (spec 048).* Each hotel's own; there is no account level.

- **`confirmation_mode`**: `instant` (default) confirms an activity a guest books in chat at once when places are free; `staff_approval` leaves each one for staff. A booking outside the catalogue always waits for staff. Bookings already waiting are not affected by a change.
- **`guest_whatsapp_updates`** and **`guest_email_updates`** (both default `true`): the channels that tell guests what happened to their booking. They control [booking updates](booking-entity-documentation.md#what-the-guest-is-told) only: activity reminders, offers and service request notices keep their own rules. With both off, bookings show the guest was not told.

## Invoice

Stored and returned only: no document reads these settings yet.

- `number_prefix` (≤ 20), `legal_name` (≤ 120), `tax_id` (≤ 60) and `footer_text` (≤ 1000) can be inherited from the account.
- `next_number` is a whole number ≥ 1 and belongs to the hotel only. Sending it at account level is `422`.

## Vouchers

- **`auto_send_on_confirmation`** (default off): when a reservation is first confirmed, it emails the voucher to the primary guest. This happens once per reservation, never for imported reservations, never to an address the guest typed in chat (`email_from_chat`; staff can still send it by hand), and the existing daily limit per reservation applies.
- **`default_templates`**: the default template for each language. It is the same default the voucher templates screen sets. A template must be one of the hotel's own, in that language (`422` otherwise), and `null` clears the default.

## Notifications

`kinds` lists every hotel notice kind:

```json
{
  "kind": "task.completed",
  "mandatory": false,
  "has_mail": false,
  "enabled": { "value": false, "source": "account" },
  "email_default": null,
  "default_email": null
}
```

- `enabled` and `email_default` are `{ value, source }`. A `null` value means the platform default applies (on; `default_email` for the email).
- `PATCH` sends `values.kinds` as `{ "<kind>": { "enabled": bool, "email_default": bool } }`.
- A kind turned off is not delivered to anyone in that hotel, on any channel.
- Mandatory kinds cannot be turned off, nor their email (`422`).
- A user's own email choice wins over the hotel's default.

## Language

Send the language of the screen with every call, signed in or not (spec 053):

```http
X-Locale: ar
```

- `en` or `ar`. Missing or anything else means `en`; it is never an error.
- It sets the language of `message`, `errors` and the names sent beside codes (permissions, settings sections, usage
  features, the activity log's `labels`), and changes nothing else. It is not saved.
- List exports, the import report and the sales template follow it too. Import problems do not: they are in the
  language of the user who uploaded the file.
- Read `body.reason`, never the text of a message:

| Status | `body.reason` | When |
| --- | --- | --- |
| 403 | `super_admin_token` | A super admin's own token on a hotel route |
| 403 | `unauthorized` | The user may not do this |
| 422 | `account_has_owner` | A second owner for an account |
| 422 | `staff_have_account_role` | A hotel can't move to another account while its staff are attached to this one |

A record that does not exist answers `404` with "Not Found"; the text no longer names a model.

How texts are written and translated: [localization.md](localization.md).

## Personal settings

| Method | Path | Body |
| --- | --- | --- |
| GET | `/settings/me` | — |
| PATCH | `/settings/me` | `{ language?: "en"\|"ar"\|null, quiet_hours?: { start: "HH:MM", end: "HH:MM" }\|null }` |

The answer is `{ language: { value, source: "user"|"hotel" }, quiet_hours, notification_preferences }`.

- `language` is the user's one language: screens, notices and emails. `null` goes back to the home hotel's default.
- A super admin saves theirs with `PATCH /api/superadmin/settings/me`, body `{ "language": "en"|"ar"|null }` (required). It answers `{ locale, locale_choice }`.
- **Quiet hours**: no notice emails during them, in the notice's hotel's time (the home hotel's time for account notices). A window may run past midnight. In-app notices still arrive.
- **Emailed even in quiet hours**: mandatory notices, `guest.escalated`, `ai_cap.reached` and `credit_limit.reached`.
- The `PATCH` works for a read-only account and is refused during a support session.

`GET /api/user` and the login answer add `locale` (in effect) and `locale_choice` (the user's own, or `null`).

## Security

Every route below is refused during a support session (`403`) and keeps working for a read-only account.

| Method | Path | Body | Answers |
| --- | --- | --- | --- |
| PUT | `/user/password` | `current_password`, `password`, `password_confirmation`, `sign_out_others` | `422` for a wrong current password or a weak one |
| GET | `/user/sessions` | — | `[{ id, device_name, user_agent, ip_address, last_ip, last_used_at, created_at, current }]` |
| DELETE | `/user/sessions/{id}` | — | `404` when not one of the caller's sessions (or not a session id) |
| DELETE | `/user/sessions` | — | Ends all but the current one: `{ revoked }` |
| POST | `/user/two-factor` | — | `{ otpauth_uri, secret }` (show `otpauth_uri` as a QR code). `409` when already on |
| POST | `/user/two-factor/confirm` | `code` (6 digits) | `{ recovery_codes: [8] }`, shown once; `token` too when the caller held an enrol-only token. `422` for a wrong code |
| POST | `/user/two-factor/recovery-codes` | `password` | `{ recovery_codes: [8] }`; the old ones stop working |
| DELETE | `/user/two-factor` | `password` | `409` while the owner requires two-factor for admins |
| DELETE | `/users/{id}/two-factor` | — | Resets another user's two-factor: an admin for employees, the owner for admins. The user is told. `403` for the caller's own |

### Login

`POST /api/login` takes an optional `device_name` (≤ 100), shown in the session list.

- **Two-factor off**: answered as before.
- **Two-factor on**: `{ two_factor_required: true, challenge }`, with no token. Then call `POST /api/login/two-factor` with `{ challenge, code }` or `{ challenge, recovery_code }`. It gives the normal login answer, or `422` for a wrong code or an expired challenge. A code is accepted once: the same code, or an older one, is refused afterwards. A challenge lasts five minutes and allows five tries, behind the login rate limit.
- **Admins who must enrol**: when the owner requires two-factor (`security.require_two_factor_for_admins`), an admin or the owner without it gets `two_factor_setup_required: true` and a token that can only enrol. Every other route answers `403` with `body.code = "two_factor_enrollment_required"`; `GET /api/user` and logout still work. Sessions opened before the rule applied to someone (it was turned on, or their two-factor was reset) become enrol-only the moment it does. After `POST /user/two-factor/confirm` the answer carries a full `token` to use from then on.

A sign-in from a device the user has not used before emails them (`account.login_alert`). Their very first sign-in does not.

## Permissions

Each hotel section has its own pair, and no employee gets them by default:

| Permission | Opens |
| --- | --- |
| `general_settings.view` / `.update` | `GET` / `PATCH /settings/hotel/general`, its logo |
| `operations_settings.view` / `.update` | `…/hotel/operations` |
| `ai_concierge_settings.view` / `.update` | `…/hotel/ai_concierge` |
| `booking_settings.view` / `.update` | `…/hotel/bookings` |
| `invoice_settings.view` / `.update` | `…/hotel/invoice`, its logo |
| `voucher_settings.view` / `.update` | `…/hotel/vouchers` |
| `notification_settings.view` / `.update` | `…/hotel/notifications` |

The account level, the credit budget and the two-factor rule have no permission: admins read them, and the owner alone changes them.
