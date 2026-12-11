# Research: Settings Module (spec 039)

Each decision starts from the code as it is on `main` (3bf9869). Paths are project-relative.

## R1. Where settings are stored

**Decision**: A code catalogue, `App\Support\Settings\SettingsCatalog`, lists every section and
field: key, validation rules, level(s), whether it is inheritable, platform default, and the
section's permissions. Values live in two places:

- **Inheritable values** are stored as JSON overrides: the account's in `hotel_groups.settings`
  (exists, unused today) and the hotel's in a new `hotels.settings` jsonb column. Both use the
  same shape: `{ "<section>": { "<field>": value } }`. A field absent from the JSON is not set
  at that level. Resetting a hotel field removes its key.
- **Hotel-only values** stay in the existing columns, so their many readers do not change:
  `currency`, `timezone`, `guest_memories_enabled`, `inspection_required` and the five
  operational default ids. The catalogue names the column for each.
- `branding`, `ai_preferences` and `proactive_settings` become inheritable. Their columns are
  dropped by a migration that first copies each non-empty value into `hotels.settings`.
  `ai_preferences` has no reader except `GetHotelSettingsTool` and `HotelResource`: it is
  replaced by the AI concierge persona fields.

**Rationale**: Fewer than 60 fields in all. JSON on the two rows that are already loaded
means no joins. A field's source is just "which JSON has the key". Hotel-only columns are read
in about 15 files (housekeeping, memories, the board and others), and moving them would
change all of those for no gain.

**Alternatives considered**: A key-value `setting_values` table, rejected: one row per field
per scope, a join on every read, and no benefit at this size. Override columns per field on
`hotels`, rejected: two columns per field and a migration for every new field.

## R2. Resolving effective values

**Decision**: `App\Support\Settings\HotelSettings::for(Hotel $hotel)` merges the platform
defaults, then `account.settings`, then `hotel.settings` for inheritable fields, and reads the
columns for hotel-only fields. It returns, per field, `value` and `source`
(`hotel` | `account` | `default`). It is memoized on the hotel model instance, so one request
or job resolves a hotel once. Every reader goes through it:

- `Hotel::proactiveSettings()`, whose signature is unchanged.
- `GuestConciergeAgent`, for persona and hours.
- `ProactiveGuardrails` and the inbound WhatsApp job, for the daily cap.
- The notification traits, for kinds and email defaults (R7).
- `User::preferredLocale()`, for the hotel's default language (R8).
- The voucher auto-send listener (R10).

`AccountSettings::for(HotelGroup)` does the same for the account level.

Proactive settings keep their shape, and the nested merge in `ProactiveSettings::merge()`
keeps its behavior. The stored value becomes overrides only: the account and hotel JSON each
hold only the keys they set, merged over `ProactiveSettings::defaults()`.

## R3. Permissions

**Decision**: There is one resource per hotel section, so the role editor groups them
cleanly. `Permission::group()` splits at the first dot and `action()` at the last, so
`settings.ai_concierge.update` would put every section in one `settings` group with clashing
actions.

| Section | Cases |
|---|---|
| General | `general_settings.view`, `general_settings.update` |
| Operations | `operations_settings.view`, `operations_settings.update` |
| AI concierge | `ai_concierge_settings.view`, `ai_concierge_settings.update` |
| Invoice | `invoice_settings.view`, `invoice_settings.update` |
| Vouchers | `voucher_settings.view`, `voucher_settings.update` |
| Notifications (hotel) | `notification_settings.view`, `notification_settings.update` |

- None of them is in `employeeDefaults()`.
- A new `SettingsPolicy` checks `allows($user, Permission::X, $hotel)`. The record is the hotel
  the request works in (`resolveHotel()`), so the same-hotel check holds.
- Account settings (all sections at account level), the credit budget and the owner's
  two-factor requirement have no permission case. Owners write them and admins of the account
  read them. They stay in the admin-only group of CLAUDE.md rule 4 because they control
  spend and security.
- Personal settings are own-data endpoints scoped to `$request->user()`, like
  `/notification-preferences`.

**CLAUDE.md change**: rule 4 lists "hotel settings" as admin-only. The plan narrows that to
"the hotel record and account settings". These sections cannot raise anyone's access:

- No section grants permissions, creates users or roles, or changes billing.
- The Operations section only chooses existing teams and categories.
- The AI concierge section changes what the AI says. That is the same kind of power as
  `knowledge_documents.update`, which roles already grant.

The hotel's credit limit is owner-only, so an employee cannot raise spend.

## R4. Counting the daily AI message cap

**Decision**: The count comes from the existing `meter_events` rows, with no new counter. For
the hotel's local day (`[startOfDay, endOfDay]` in `hotel.timezone`, converted to UTC), it
counts:

- `feature_code = ai_messages` with `source_type = Guest`. This is the inbound concierge
  reply, metered once per inbound message after the model answered, in
  `ProcessInboundWhatsAppMessageJob::replyFor()`. One reply is therefore one count, however
  `WhatsAppMessageService` splits it (Clarification Q4).
- `feature_code = proactive_messages_sent`, metered once per proactive send in
  `SendProactiveMessageJob`.

The query uses the existing `meter_events (hotel_id, occurred_at)` index.

- Admin advisor messages (`AiAdvisorController`, WhatsApp admin turns) are not counted.
- The cap holding message is not metered, so it does not count.
- A refused or failed generation is not metered, so it does not count (FR-016).

**Where it is checked**: in `App\Services\Concierge\DailyAiMessageCap` (`reached(Hotel)`,
`afterSend(Hotel)`), called from:

- `ProcessInboundWhatsAppMessageJob::replyFor()`, for guests only. It runs after the suspended
  check and before `generation_started_at` is stamped, so a capped message never starts a
  turn.
- `ProactiveGuardrails::check()`, after the credits check. It returns a new
  `ProactiveSkipReason::HOTEL_DAILY_CAP`, deferred to the next local day's milestone time,
  the same as `DAILY_CAP`. The existing daily skipped-messages summary lists it like any
  other reason.

`afterSend()` runs right after each metering call. It sends "nearing" once the count reaches
`ceil(0.8 × cap)` and "reached" once it reaches the cap, through `StaffNotices::deliver()`
with the subjects `ai-cap-near:{hotel}:{Y-m-d}` and `ai-cap-reached:{hotel}:{Y-m-d}`. The
existing `notification_receipts` dedupe then gives one notice per hotel per day.

**Concurrency bound**: inbound jobs for one hotel can run at once on the `realtime` lane. Two
turns admitted at `cap − 1` both answer, so a day can overshoot by at most the number of
turns in flight, which is bounded by the realtime workers. The spec accepts that a turn in
progress completes (edge cases). Tests run sequentially and assert the exact cap. A strict
reservation counter was rejected: it needs a decrement on every failure path of a 500-line
job for a bound of a few messages.

## R5. What the guest gets at the cap or the hotel's credit limit

**Decision**: A new `capReachedReply()` mirrors the existing `creditsExhaustedReply()`:

- It escalates through `GuestRequestService::escalate()`, which keeps one open escalation per
  guest and appends later messages.
- It returns the hotel's holding message, or `__('concierge.cap_holding_reply')` in the
  guest's language when the hotel has not written one.
- The holding message is sent at most once per conversation per local day. A Cache key
  `ai-cap-reply:{hotel}:{phone}:{Y-m-d}` stays until the hotel's local midnight. Later
  messages are stored as `THROTTLED`, with no reply.

The same path serves the hotel credit limit (R6), with the key prefix
`hotel-credit-limit-reply` and a reset at the end of the billing period instead of midnight.

## R6. The hotel credit limit and alert levels

**Decision**:

- **Where the values live**: the limits are stored on the account, in
  `hotel_groups.settings.credit_budget.hotel_limits` (`{hotel_id: int}`), because only the
  owner sets them. The alert levels are stored in `credit_budget.alert_levels`, a list of 1–3
  ints from 1 to 99.
- **Usage**: `App\Services\Billing\HotelCreditBudget::used(hotelId)` sums the `debit` entries
  of `credit_entries` for the hotel since `CreditStatement::periodStart()`. It uses the
  existing `(hotel_group_id, hotel_id, occurred_at)` index. It lives in `Services/Billing`,
  which `CreditsNeverBlockTest` exempts, and it reads entries, not `CreditBalances`.
- **Checked in** `AiCostContext::for()`, outermost context only, right after the credits
  check: it throws `HotelCreditLimitReachedException extends AiRefusedException`. Every AI
  caller already catches `AiRefusedException`, so the hotel's advisor, insights and
  recommendations stop without call-site changes.
  - `ProcessInboundWhatsAppMessageJob` catches it before the generic `AiRefusedException`
    catch and uses R5.
  - `ProactiveGuardrails` checks it too, with `ProactiveSkipReason::HOTEL_CREDIT_LIMIT` (skip,
    not defer: the period may be weeks away).
- **Notices**: `CreditLedger` calls `HotelCreditBudget::afterSpend()` after a debit commits,
  beside `CreditAlerts::afterSpend()`. It sends "nearing" at 80% and "reached" at 100%,
  deduped per hotel and period key through `notification_receipts`.
- **Alert levels**: `CreditAlerts` reads the account's levels instead of the fixed 80 and
  keeps 100 (exhausted) always. `credit_alerts.threshold` is already an int, so any level
  dedupes. The fixed `credits_threshold_80_*` texts become one
  `credits_threshold_title`/`_body` pair with a `:percent` parameter. The 100 texts are kept.

**Hotel moves**: limits are stored on the account, so a hotel moved to another account loses
its limit. The old account's entry is ignored, because `limit()` only reads the hotel's
current account, and the new owner sets a limit again if they want one.

**Alternatives considered**: Storing the limit on the hotel row, rejected: an admin who can
update the hotel would be next to it, and the owner is the only writer. A hard reservation of
credits per hotel, rejected: a limit caps use, it does not split the balance (spec edge case).

## R7. Hotel notice settings, email defaults and quiet hours

**Decision**: All of it sits in the two notification traits (FR-028), so no individual
notification class changes.

- **Kinds turned off**: `RoutedByKind::routedShouldSend()` also returns false when
  `HotelSettings::for($hotel)->kindEnabled($kind)` is false. `shouldSend` runs per channel at
  delivery, so in-app and email are both stopped. Mandatory kinds always count as enabled,
  and the request validation refuses turning them off (FR-026). Account-scope kinds have no
  hotel and are never affected.
- **Email default**: `ChannelsByKind::via()` replaces `$notifiable->wantsEmail($kind)` with
  `NotificationChannels::email($notifiable, $kind, $hotelId)`, which checks in this order:
  1. The kind has no mail channel: no email.
  2. The kind is mandatory: email.
  3. The user's own choice, if they made one (`notification_preferences`).
  4. The hotel's email default for the kind (inheritable).
  5. `$kind->emailByDefault()`.

  `User::wantsEmail()` keeps its signature and delegates to it with no hotel, for the
  preferences screen.
- **Quiet hours**: the user gets new `quiet_hours_start` and `quiet_hours_end` columns (time,
  null = none). `via()` drops `mail` while the local time is inside them.
  - Local time is the notice's hotel timezone, or the user's home hotel timezone for notices
    with no hotel.
  - Windows that span midnight are handled, and equal start and end means none.
  - `NotificationKind::passesQuietHours()` is true for mandatory kinds, `GUEST_ESCALATED`,
    `AI_CAP_REACHED` and `HOTEL_CREDIT_LIMIT_REACHED`.

  `via()` runs when the queued notice is sent, so a dropped email is never sent later
  (FR-033).
- **New kinds**:

  | Kind | Scope | Recipients | Channels | Mandatory |
  |---|---|---|---|---|
  | `ai_cap.near` | hotel | admins + owner | both | no |
  | `ai_cap.reached` | hotel | admins + owner | both | no (passes quiet hours) |
  | `credit_limit.near` | hotel | admins + owner | both | no |
  | `credit_limit.reached` | hotel | admins + owner | both | no (passes quiet hours) |
  | `account.login_alert` | account | the user | mail | yes |
  | `account.two_factor_reset` | account | the user | both | yes |

  "Admins + owner" is a new `NotificationRecipients::adminsAndOwner(hotelId)`, the existing
  admins-then-owner fallback taken as the primary list. The kinds have `permission() = null`,
  so no role adds recipients (Clarification Q6).

## R8. Staff language

**Decision**:

- `users.locale` (nullable `en`|`ar`) is added.
- `User` implements `HasLocalePreference`, and `preferredLocale()` returns the user's choice,
  else the home hotel's `general.language` (inheritable, default `en`). Laravel's
  notification sender already wraps each notifiable's channels in `withLocale()`, and every
  notice computes `title()`/`body()` lazily with `__()`, so both channels follow.
- `RoutedByKind::toMail()`'s hard-coded "Hello {name}," becomes
  `__('notifications.greeting', ['name' => …])`.
- `UserResource` adds `locale` (effective) and `locale_choice` (stored).
- Guest-facing text keeps following `guests.preferred_language`.

The home hotel is used because `preferredLocale()` has no notice context. Per-notice hotel
languages would let one user receive two languages, which nobody asked for.

## R9. AI concierge persona and working hours

**Decision**:

- `GuestConciergeAgent::instructions()` gets a `HOTEL PERSONA` block built from the
  section: name, tone, greeting (used on the first reply of a conversation day), sign-off and
  reply languages. The language rule (FR-012) is stated there.
- The fields are plain text, are capped at 300 characters each, and are inserted as quoted
  data, so the prompt structure cannot be overridden by them.
- **Working hours**: `{days: [1..7], start, end}`, or null for always. They affect handoffs
  only (Clarification Q1). `EscalateToHumanTool` and the R5 escalations pass the hotel's
  handoff team to `GuestRequestService::escalate()`.
  - The escalation task is assigned to that team when the team is active. Its members then
    get the existing `TASK_ASSIGNED` notice.
  - When the team is missing, the task stays unassigned as today, and the section's read
    reports `handoff_team_missing: true`.
  - Outside working hours, `EscalateToHumanTool`'s result includes `after_hours_message`,
    which the instructions tell the model to pass on as written.

## R10. Automatic voucher email

**Decision**:

- The request logic of `ReservationVoucherController::email()` moves to
  `App\Services\Vouchers\VoucherEmailRequests::request(reservation, recipient, key, options,
  requestedBy)`. The controller and the auto-send both call it.
- A `ReservationVoucherAutoSend` listener on the `Reservation` `saved` event fires when the
  status becomes `confirmed`: on create with `confirmed`, or on a change to `confirmed`.
  - It needs `vouchers.auto_send_on_confirmation` on and a primary guest with an email.
  - It skips reservations written by the import: `ReservationImportContext::running()`, a
    static flag set by the import jobs around their writes, reset in `TestCase` like
    `TenantContext`.
- It dispatches after commit with `request_key = 'auto-confirmation'`. The unique
  `(reservation_id, request_key)` makes it once per reservation ever, so a later
  re-confirmation sends nothing (edge case).
- System requests have `requested_by = null`. The per-user hourly cap is skipped for them, and
  the per-reservation daily cap still applies.
- The default template per language is the existing `voucher_templates.is_default`. The
  section reads and sets it through `VoucherTemplateService`, so there is one source of truth.

## R11. Password, sessions, two-factor, login alerts

**Decision**:

- **Change password**: `PUT /api/user/password` with `current_password` (Laravel's
  `current_password` rule), `password` (`confirmed`, `Password::defaults()` as in
  `ResetPasswordRequest`) and `sign_out_others`. With `sign_out_others`, every token of the
  user except `currentAccessToken()` is deleted.
- **Sessions**: `personal_access_tokens` gains `ip_address`, `user_agent` and `device_name`,
  set when login issues the token, plus `last_ip`. A listener on Sanctum's
  `TokenAuthenticated` event fills `last_ip`. The event fires before `Guard::updateLastUsedAt()`
  saves `last_used_at`, so it costs no extra query.
  - `GET /api/user/sessions` lists the user's tokens, impersonation tokens excluded.
  - `DELETE /api/user/sessions/{id}` and `DELETE /api/user/sessions` (all others) revoke them.
- **Two-factor**: `pragmarx/google2fa` (RFC 6238 TOTP, no framework coupling). It may need
  `--ignore-platform-req=php`, per the project memory.
  - New `users` columns: `two_factor_secret` (encrypted cast), `two_factor_recovery_codes`
    (encrypted JSON of bcrypt hashes; 8 codes, shown once) and `two_factor_confirmed_at`.
  - Enrollment is a start step that returns an `otpauth://` URI for the frontend's QR code,
    then a confirm step with a code.
  - Turning it off needs the current password. Recovery codes can be regenerated.
- **Login with two-factor**: `POST /login` still checks the password. When two-factor is on,
  it answers `200 {two_factor_required: true, challenge}` with no token. The challenge is a
  random 40-character key in Cache for 5 minutes, holding the user id.
  `POST /login/two-factor {challenge, code | recovery_code}` issues the token. It sits behind
  `throttle:login`, and a challenge allows 5 attempts (FR-043).
- **Owner requirement**: `hotel_groups.settings.security.require_two_factor_for_admins`.
  - Login for an admin, or the owner, without two-factor issues a token with the single
    ability `two-factor:enroll`.
  - A new `two_factor_enrolled` middleware, added to the tenant group after `auth:sanctum`,
    answers `403 {code: two_factor_enrollment_required}` unless the token can `*`.
  - The enrollment routes, `GET /user` and `/logout` opt out. On confirm, the restricted token
    is replaced by a full one in the response.
  - Impersonation tokens are created with `*` and are unaffected.
- **Reset by another user**: `DELETE /api/users/{user}/two-factor`, authorized by
  `UserPolicy::update`, which already limits editing admins to the owner. It is recorded in
  the event log and sends `account.two_factor_reset`.
- **Login alert**: a new `user_devices` table holds user id, a fingerprint (sha256 of
  user agent and device name), and the first and last seen times.
  - A login (token issued) from an unknown fingerprint inserts a row and sends
    `account.login_alert`, unless the user had no device row at all: their first login is not
    an alert. This settles the outstanding item from clarification.
- **Guards**:
  - Every security route has `not_impersonating`, which runs before route-model binding
    (FR-041).
  - Every write opts out of `subscription_active` and is listed in
    `SubscriptionRouteInventoryTest` (FR-042).

## R12. The hotel record endpoint and the setup wizard

**Decision**:

- `HotelController::update` keeps its route and admin-only `HotelPolicy::update` for the hotel
  record: name, contact details, address, WhatsApp number.
- The moved fields are refused there with a 422 that names `/api/settings/hotel/{section}`:
  branding, currency, timezone, AI preferences, proactive settings, guest memories,
  inspection required and the operational default ids. The helpers that validate them
  (`withoutStrandedCategories`, `invalidHousekeepingDefaults`, `mergedProactiveSettings`,
  the guest memories audit, the inspection clock) move into the Operations and AI concierge
  section handlers unchanged.
- `HotelResource` drops `branding`, `ai_preferences` and `proactive_settings`. They are read
  from settings.
- This is a breaking change, documented in `docs/latest-changes-2026-12-09.md` (FR-007).
- The setup wizard (spec 033) and `HotelOperationalDefaults` keep writing the hotel-only
  columns directly. They write no inheritable field, so nothing there moves.

## R13. Audit

**Decision**: Each section write calls
`EventLogger::record($subject, 'settings_updated', changes: [field => ['from' => …, 'to' => …]],
context: ['level' => …, 'section' => …])`.

- The subject is the hotel, the account (`HotelGroup`) or the user.
- A reset records `to: null` with `context.reset: true`.
- No field in scope is secret. Two-factor secrets and recovery codes are never part of a
  settings write: two-factor events record only `two_factor_enabled`, `two_factor_disabled`,
  `two_factor_reset` and `recovery_codes_regenerated`.
- The existing `guest_memories_toggled` event is still written for that field, because
  `GuestMemoryApiTest` and `ImpersonationTest` assert it (event type
  `hotel.guest_memories_toggled`).
