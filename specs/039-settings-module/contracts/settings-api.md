# Contract: Settings API (spec 039)

- Every body is `{ message, code, body }` from `apiResponse()`.
- Every route is in the tenant group of `routes/api.php`, so the whole stack applies:
  `api.key → auth:sanctum → throttle:api → tenant → not_suspended → hotel_choice →
  no_super_admin → subscription_active`, plus `two_factor_enrolled` from P4.
- Hotel routes work in the hotel the request works in: `X-Hotel-Id` or the default
  (spec 025). No hotel id is taken from the path or the body.

## Field envelope

Each inheritable field is returned as:

```json
{ "value": "#0B3D91", "source": "account", "account_value": "#0B3D91" }
```

- `source` is one of `hotel`, `account` or `default`.
- `account_value` is the value the hotel would get on reset (null when unset at the
  account).
- Hotel-only fields have `source: "hotel"` and no `account_value`.

## Hotel level

### `GET /api/settings/hotel`

This returns every section the caller may view, keyed by section, plus `permissions`, a map
of section to `{view, update}` for the UI. A section without view permission is left out.

- **200**: returned for any user who can view at least one section.
- **403**: returned when they can view none.

### `GET /api/settings/hotel/{section}`

`section` is one of `general`, `operations`, `ai_concierge`, `invoice`, `vouchers` or
`notifications`.

- **200**: the section's fields in the envelope.
- **403**: the caller lacks `<section>_settings.view`.
- **404**: unknown section.

`ai_concierge` adds:

```json
"usage": { "ai_messages_today": 37, "daily_message_cap": 50 },
"handoff_team_missing": false
```

`notifications` returns `kinds` as a list:
`[{ kind, label, mandatory, has_mail, enabled: <envelope>, email_default: <envelope> }]`,
for every hotel-scope kind.

### `PATCH /api/settings/hotel/{section}`

```json
{ "values": { "tone": "formal", "daily_message_cap": 50 }, "reset": ["greeting"] }
```

- **200**: the updated section. One `settings_updated` event is recorded, listing only the
  fields that changed.
- **403**: the caller lacks `<section>_settings.update`.
- **422**:
  - an unknown field;
  - a field failing its rules;
  - a field both set and reset;
  - a reset of a hotel-only field;
  - a mandatory kind turned off or its email turned off;
  - an `operations` team or category that is not the hotel's own, active one (today's rules).
- **402**: the account is read-only (`subscription_active`, unchanged).

Partial objects (`proactive`, `branding`, `working_hours`, `kinds.<kind>`) are merged over the
level's current value, as `proactive_settings` is today. `reset` takes field keys or dotted
sub-keys (`proactive.quiet_hours`, `kinds.task.completed`).

### `POST /api/settings/hotel/{section}/logo`

Multipart `logo` (png/jpg/webp, ≤ 2 MB, ≥ 200 px short side), for `general` and `invoice`. It
stores the file on the private disk and sets `logo_path`.

- **200**: the section.
- **403**, **422**: as for `PATCH`.

`DELETE` on the same path clears the hotel's logo override.

## Account level

Admins of the account read it. Only the owner writes it. There is no permission case.

| Method | Path | Notes |
|---|---|---|
| `GET` | `/api/settings/account` | Every account section: `general` (`branding`, `language`, `default_currency`, `default_timezone`), `ai_concierge`, `invoice`, `notifications`, `credit_budget`, `security`. 403 for employees |
| `GET` | `/api/settings/account/{section}` | One section |
| `PATCH` | `/api/settings/account/{section}` | Same body as the hotel `PATCH`. 403 for a non-owner. `not_impersonating` for `security` |
| `POST`/`DELETE` | `/api/settings/account/{section}/logo` | `general`, `invoice` |

`default_currency` and `default_timezone` write the existing `hotel_groups` columns, and never
change existing hotels (FR-005a).

`credit_budget` body and read:

```json
{
  "hotel_limits": [{ "hotel_id": "…", "hotel_name": "…", "limit": 1000, "used": 640 }],
  "alert_levels": [50, 90],
  "period_started_at": "2026-12-01T00:00:00Z"
}
```

The `PATCH` takes `values.hotel_limits` as `{hotel_id: int|null}`, where null removes the
limit. A hotel id outside the account gets a 422.

## Personal level

These are the caller's own settings, with no permission. Writes opt out of
`subscription_active` and carry `not_impersonating`.

| Method | Path | Body | Notes |
|---|---|---|---|
| `GET` | `/api/settings/me` | — | `language` (`{value, source}`; `source` is `user` or `hotel`), `quiet_hours` (`{start, end}` or null), `notification_preferences` (the existing list, unchanged shape) |
| `PATCH` | `/api/settings/me` | `{ language?: "en"\|"ar"\|null, quiet_hours?: {start, end}\|null }` | `language: null` goes back to the hotel default |

`GET` and `PUT /api/notification-preferences` are kept unchanged. The settings screen may use
either.

`GET /api/user` and the login response add `locale` (effective) and `locale_choice` (stored,
or null). These are additive.

## Security (P4)

Every route below carries `not_impersonating` and `withoutMiddleware('subscription_active')`.

| Method | Path | Body | Responses |
|---|---|---|---|
| `PUT` | `/api/user/password` | `current_password`, `password`, `password_confirmation`, `sign_out_others` (bool) | 200. 422 for a wrong current password or a weak password |
| `GET` | `/api/user/sessions` | — | 200 `[{ id, device_name, user_agent, ip_address, last_ip, last_used_at, created_at, current }]`. Impersonation tokens are excluded |
| `DELETE` | `/api/user/sessions/{id}` | — | 200. 404 when the id is not one of the caller's tokens |
| `DELETE` | `/api/user/sessions` | — | 200 `{ revoked: n }`: all but the current one |
| `POST` | `/api/user/two-factor` | — | 200 `{ otpauth_uri, secret }`: started, not yet on. 409 when already on |
| `POST` | `/api/user/two-factor/confirm` | `code` | 200 `{ recovery_codes: [8], token? }`. `token` is returned when the caller held an enrollment-only token. 422 for a wrong code |
| `POST` | `/api/user/two-factor/recovery-codes` | `password` | 200 `{ recovery_codes: [8] }`. The old codes stop working |
| `DELETE` | `/api/user/two-factor` | `password` | 200. 422 for a wrong password. 409 when the owner requires two-factor and the caller is an admin |
| `DELETE` | `/api/users/{user}/two-factor` | — | 200. `UserPolicy::update`: an admin for employees, the owner for admins. Notifies the user. Records `two_factor_reset` |

### Login changes

`POST /api/login` (public, `throttle:login`):

- **Two-factor off**: unchanged. The body adds `two_factor_setup_required: true` when the
  token is enrollment-only (an admin of an account that requires two-factor, not yet
  enrolled).
- **Two-factor on**: 200 `{ two_factor_required: true, challenge }`, with no token.

`POST /api/login/two-factor` (public, `throttle:login`):
`{ challenge, code }` or `{ challenge, recovery_code }`.

- **200**: the normal login body.
- **422**: a wrong code. Each challenge allows 5 attempts and lasts 5 minutes; after that, a
  422 for an expired challenge.

Login also accepts an optional `device_name` (≤ 100). It is stored on the token and is part
of the device fingerprint.

### Enrollment-only tokens

Any tenant route other than the following answers
`403 { message, code: 403, body: { code: "two_factor_enrollment_required" } }`:

- `POST /api/user/two-factor`
- `POST /api/user/two-factor/confirm`
- `GET /api/user`
- `POST /api/logout`

## New notice kinds

These rows go in `docs/notifications-api-documentation.md`.

| Kind | Scope | Recipients | Channels | Mandatory | Passes quiet hours |
|---|---|---|---|---|---|
| `ai_cap.near` | hotel | admins + owner | in-app, email | no | no |
| `ai_cap.reached` | hotel | admins + owner | in-app, email | no | yes |
| `credit_limit.near` | hotel | admins + owner | in-app, email | no | no |
| `credit_limit.reached` | hotel | admins + owner | in-app, email | no | yes |
| `account.login_alert` | account | the user | email | yes | yes |
| `account.two_factor_reset` | account | the user | in-app, email | yes | yes |

## Breaking change

`PUT /api/hotel/{hotel}` answers 422 for the following fields, naming the settings section
for each:

- `branding`, `currency`, `timezone`, `ai_preferences`, `proactive_settings`
- `guest_memories_enabled`, `inspection_required`
- `housekeeping_team_id`, `cleaning_task_category_id`, `inspection_task_category_id`,
  `maintenance_team_id`, `maintenance_task_category_id`

`GET /api/hotel/{hotel}` no longer returns `branding`, `ai_preferences` or
`proactive_settings`.

This is summarized in `docs/latest-changes-2026-12-09.md`.

## Permissions

These rows go in `docs/staff-roles-api-documentation.md` and
`PermissionAuthorizationResourcesTest`.

| Permission | Endpoints |
|---|---|
| `general_settings.view` / `.update` | `GET` / `PATCH` / logo `/api/settings/hotel/general` |
| `operations_settings.view` / `.update` | `…/hotel/operations` |
| `ai_concierge_settings.view` / `.update` | `…/hotel/ai_concierge` |
| `invoice_settings.view` / `.update` | `…/hotel/invoice` (+ logo) |
| `voucher_settings.view` / `.update` | `…/hotel/vouchers` |
| `notification_settings.view` / `.update` | `…/hotel/notifications` |
