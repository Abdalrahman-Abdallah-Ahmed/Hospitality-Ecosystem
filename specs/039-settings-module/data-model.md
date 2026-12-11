# Data Model: Settings Module (spec 039)

There is no production data (development stage), so migrations need no backfill beyond the
one copy in M2.

## Settings catalogue

`App\Support\Settings\SettingsCatalog` is code, not a table. Each field has a key, rules,
levels, whether it is inheritable (I), a platform default, and its storage: JSON for
inheritable fields, or the hotel column named.

### General (`general_settings.*`) — P1

| Field | Type / rules | Levels | I | Default | Storage |
|---|---|---|---|---|---|
| `branding` | object: `primary_color` (hex), `secondary_color` (hex), `logo_path` (uploaded image, ≤ 2 MB) | account, hotel | ✓ | `{}` | JSON |
| `language` | `en` \| `ar` (default staff language, P3) | account, hotel | ✓ | `en` | JSON |
| `currency` | ISO 4217, 3 letters | hotel (account: `default_currency` pre-fills new hotels) | — | — | `hotels.currency` |
| `timezone` | IANA timezone | hotel (account: `default_timezone` pre-fills new hotels) | — | — | `hotels.timezone` |

### Operations (`operations_settings.*`) — P1, hotel only

| Field | Storage | Rules (unchanged from `HotelController`) |
|---|---|---|
| `housekeeping_team_id`, `cleaning_task_category_id`, `inspection_task_category_id`, `maintenance_team_id`, `maintenance_task_category_id` | existing columns | the hotel's own active teams and their categories; changing a team clears a stranded category |
| `inspection_required` | `hotels.inspection_required` | turning it on stamps `inspection_required_since` |
| `guest_memories_enabled` | `hotels.guest_memories_enabled` | still also writes the `guest_memories_toggled` event |

### AI concierge (`ai_concierge_settings.*`) — P2, account and hotel, all inheritable

| Field | Type / rules | Default |
|---|---|---|
| `assistant_name` | string ≤ 60 | null (no name) |
| `tone` | `formal` \| `friendly` | `friendly` |
| `greeting`, `sign_off` | string ≤ 300 | null |
| `reply_languages` | non-empty list of `en`/`ar`, ordered; the first is the fallback | `["en","ar"]` |
| `working_hours` | null, or `{days: list<1..7>, start: "HH:MM", end: "HH:MM"}` | null (staff always available) |
| `after_hours_message` | string ≤ 500 | null (platform text, en/ar) |
| `handoff_team_id` | the hotel's active team; hotel level only (a team is hotel-specific) | null |
| `cap_holding_message` | string ≤ 500 | null (platform text `concierge.cap_holding_reply`, en/ar) |
| `daily_message_cap` | integer ≥ 1, or null = no limit | null |
| `proactive` | object; the existing `ProactiveSettings` keys and rules (`enabled`, `triggers`, `quiet_hours`, `daily_cap` 1–3, `milestone_time`, `reminder`) | `ProactiveSettings::defaults()` |

Read-only fields returned with the section: `usage.ai_messages_today`,
`usage.daily_message_cap`, and `handoff_team_missing`.

### Invoice (`invoice_settings.*`) — P2

| Field | Rules | Levels | I |
|---|---|---|---|
| `number_prefix` | string ≤ 20 | account, hotel | ✓ |
| `next_number` | integer ≥ 1, default 1 | hotel | — (stored in hotel JSON, never inherited) |
| `legal_name`, `tax_id` | string ≤ 120 / ≤ 60 | account, hotel | ✓ |
| `footer_text` | string ≤ 1000 | account, hotel | ✓ |
| `logo_path` | uploaded image ≤ 2 MB | account, hotel | ✓ |

### Vouchers (`voucher_settings.*`) — P2, hotel only

| Field | Rules | Storage |
|---|---|---|
| `auto_send_on_confirmation` | bool, default false | hotel JSON |
| `default_templates` | `{en: template_id \| null, ar: template_id \| null}`; the hotel's own templates of that language | `voucher_templates.is_default`, through `VoucherTemplateService` |

### Notifications (`notification_settings.*`) — P3, account and hotel, inheritable

| Field | Rules | Default |
|---|---|---|
| `kinds.<kind>.enabled` | bool; hotel-scope kinds only; `false` refused for mandatory kinds | true |
| `kinds.<kind>.email_default` | bool; only for kinds with mail; `false` refused for mandatory kinds | `NotificationKind::emailByDefault()` |

### Credit budget — P2, account only, owner writes

| Field | Rules | Default |
|---|---|---|
| `credit_budget.hotel_limits` | `{hotel_id: integer ≥ 1}`, hotels of the account only | `{}` (no limits) |
| `credit_budget.alert_levels` | list of 1–3 distinct integers 1–99 | `[80]` (today's level); 100 is always sent |

### Security — P4, account only, owner writes

| Field | Rules | Default |
|---|---|---|
| `security.require_two_factor_for_admins` | bool | false |

## Migrations

| # | File | Change |
|---|---|---|
| M1 | `2026_12_09_000001_add_settings_to_hotels_table.php` | `hotels.settings` jsonb, not null, default `{}` |
| M2 | `2026_12_09_000002_move_hotel_settings_into_json.php` | copy non-empty `branding`, `proactive_settings` into `settings.general.branding` / `settings.ai_concierge.proactive`; drop `branding`, `ai_preferences`, `proactive_settings` |
| M3 | `2026_12_09_000003_add_personal_settings_to_users_table.php` | `users.locale` (string(2) null), `quiet_hours_start`, `quiet_hours_end` (time null) — P3 |
| M4 | `2026_12_09_000004_add_two_factor_to_users_table.php` | `two_factor_secret` (text null, encrypted), `two_factor_recovery_codes` (text null, encrypted), `two_factor_confirmed_at` (timestamp null) — P4 |
| M5 | `2026_12_09_000005_add_device_fields_to_personal_access_tokens.php` | `ip_address`, `last_ip` (string(45) null), `user_agent` (string(512) null), `device_name` (string(100) null) — P4 |
| M6 | `2026_12_09_000006_create_user_devices_table.php` | `id` uuid, `user_id` fk cascade, `fingerprint` char(64), `user_agent`, `first_seen_at`, `last_seen_at`, `last_ip`; unique `(user_id, fingerprint)` — P4 |

There are no new tables for counts:

- The daily AI message count is derived from `meter_events` (research R4).
- A hotel's credit usage is derived from `credit_entries` (R6).
- Once-per-day and once-per-period notices use `notification_receipts`.

## Models

| Model | Change |
|---|---|
| `Hotel` | `settings` fillable and cast `array`. `branding`, `ai_preferences`, `proactive_settings` removed. `proactiveSettings()` reads `HotelSettings::for($this)` |
| `HotelGroup` | `settings` already fillable and cast. Written only through the account settings service |
| `User` | `locale`, `quiet_hours_start`, `quiet_hours_end` fillable. Two-factor columns hidden and not fillable (written by `TwoFactor` only). Implements `HasLocalePreference`. `devices()` relation |
| `UserDevice` (new) | UUID, no `SoftDeletes`: a device marker overwritten in place, like `NotificationPreference` (Complexity Tracking) |
| `PersonalAccessToken` (new app model, set with `Sanctum::usePersonalAccessTokenModel`) | adds the four device columns to fillable |

## Value objects and services

| Class | Role |
|---|---|
| `App\Support\Settings\SettingsCatalog` | sections, fields, rules, levels, defaults, permissions |
| `App\Support\Settings\HotelSettings` | effective values and sources for a hotel; `get()`, `section()`, `kindEnabled()`, `emailDefault()`; memoized per model instance |
| `App\Support\Settings\AccountSettings` | the account level, read and validated against the catalogue |
| `App\Services\Settings\SettingsWriter` | validates a section write or reset for a level, applies it in a transaction, records `settings_updated` |
| `App\Services\Concierge\DailyAiMessageCap` | `used()`, `reached()`, `afterSend()` (R4) |
| `App\Services\Billing\HotelCreditBudget` | `used()`, `reached()`, `afterSpend()` (R6) |
| `App\Services\Notifications\NotificationChannels` | the email decision and quiet hours (R7) |
| `App\Services\Vouchers\VoucherEmailRequests` | the voucher email request moved out of the controller (R10) |
| `App\Services\Auth\TwoFactor`, `LoginChallenge`, `DeviceRecognition` | R11 |

## Enum changes

- `Permission`: the 12 cases in research R3.
- `NotificationKind`: `AI_CAP_NEAR`, `AI_CAP_REACHED`, `CREDIT_LIMIT_NEAR`,
  `CREDIT_LIMIT_REACHED`, `ACCOUNT_LOGIN_ALERT`, `ACCOUNT_TWO_FACTOR_RESET`, and a new
  `passesQuietHours()` method.
- `ProactiveSkipReason`: `HOTEL_DAILY_CAP`, `HOTEL_CREDIT_LIMIT`.
- `ConciergeTone` (new): `formal`, `friendly`.

## State notes

- **Inheritable field**: unset at both levels gives the default. Set at the account gives
  `account`. Set at the hotel gives `hotel`. A hotel reset goes back to `account` or
  `default`. Clearing the account value moves non-overriding hotels to `default`.
- **Daily cap per hotel per local day**: open, then `near` (notice sent), then `reached` (notice
  sent, AI stops for guests, proactive deferred). It reopens at local midnight, or at once
  when the cap is raised or cleared.
- **Hotel credit limit per period**: the same three states. It reopens when the period
  changes or the limit is raised.
- **Two-factor**: off, then started (secret stored, not confirmed), then on (confirmed). From
  on, it goes back to off when disabled with the password or reset by an admin.
