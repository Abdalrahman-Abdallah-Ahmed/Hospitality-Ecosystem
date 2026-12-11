---

description: "Task list for the settings module: account, hotel and personal settings"
---

# Tasks: Settings Module — Account, Hotel and Personal Settings

**Input**: Design documents from `specs/039-settings-module/`

**Prerequisites**: [plan.md](plan.md), [spec.md](spec.md), [research.md](research.md), [data-model.md](data-model.md), [contracts/settings-api.md](contracts/settings-api.md), [quickstart.md](quickstart.md)

**Tests**: Included. `CLAUDE.md` and the constitution require them. [quickstart.md](quickstart.md) lists the 30 scenarios they must prove, numbered Q1–Q30 below.

**Organization**: By user story, in the spec's priority order.

- **Phase 2 (foundation)**: the catalogue, resolver, writer, permissions, policy and the `hotels.settings` migrations. Every story reads or writes settings through them.
- **US1**: adds the endpoints that every later section uses.
- **US2**: has four parts (AI concierge, credit budget, invoice, vouchers) that can be built in parallel once US1 is done.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: Can run in parallel (different files, no dependency on an unfinished task)
- **[Story]**: The user story in [spec.md](spec.md) this task belongs to

## Rules for every task

- **Reading settings**: every read of an inheritable value goes through
  `App\Support\Settings\HotelSettings::for($hotel)` or `AccountSettings::for($account)`. Never
  read `hotels.settings` or `hotel_groups.settings` JSON directly outside `app/Support/Settings/`
  and `App\Services\Settings\SettingsWriter`.
- **Writing settings**: every write goes through `SettingsWriter`, which validates against
  `SettingsCatalog`, runs in a transaction and records one
  `EventLogger::record($subject, 'settings_updated', changes: [field => ['from' => …, 'to' => …]], context: ['level' => …, 'section' => …])`
  listing only the fields that changed (research R13).
- **Which hotel**: hotel routes work only in `resolveHotel($request->user())`. A `hotel_id` in
  a path or body is never used to pick the hotel (research R3).
- **Authorization**:
  - Hotel sections use `$this->authorize('view'|'update', [SettingsSection, $hotel])`, through
    `SettingsPolicy` and `ChecksPermissions::allows()`.
  - Account sections and the credit budget use `isOwner()` to write and `isOwner() || isAdmin()`
    (same account) to read.
  - Never `isAdmin()` in a hotel section check, and no super admin bypass.
- **Notices**:
  - Recipients come only from `NotificationRecipients`.
  - Sends go through `StaffNotices::deliver(subject, users, notification)`.
  - Classes use `RoutedByKind` (or `ChannelsByKind` for account-scope kinds), stay on the
    `default` lane, and set `deleteWhenMissingModels`.
- **Texts**: every text goes in `lang/en/<file>.php` **and** `lang/ar/<file>.php` with
  identical keys. Arabic is a real translation.
- **Controllers** stay thin and return `apiResponse()` with Resources.
- **New write routes** a read-only account must keep using get
  `withoutMiddleware('subscription_active')` and a row in
  `tests/Feature/Invariants/SubscriptionRouteInventoryTest.php`.
- **Credential and user-editing routes** get `->middleware('not_impersonating')`.
- **Feature tests**:
  - `uses(RefreshDatabase::class)`.
  - The API key is set in `beforeEach`: `putenv('API_KEY=test-api-key')` +
    `config(['app.api_key' => 'test-api-key'])`.
  - Records are built with `Model::create([...])` (only `UserFactory` exists).
  - Use `Notification::fake()` and `$this->travelTo()`.
  - Build an employee with a `StaffRole` granting exactly the permission under test, and one
    without it.
  - Write each story's tests first and watch them fail.
- **Test runs**: one at a time on this machine.
  - Module run: `php artisan test tests/Feature/<Module> --parallel --processes=4`.
  - Several modules: pass the paths serially.
  - Zero tests reported is a failure.
- **Limits**:
  - Never edit a shipped migration, and never edit an invariant test only to make it pass.
  - Commit only when asked, with no co-author trailer.

---

## Phase 1: Setup

- [X] T001 Create and switch to branch `039-settings-module` from `main`, start Postgres (`docker compose -f .postgres/compose.yaml up -d`), and record a green baseline with `php artisan test tests/Feature/Core --parallel --processes=4`
- [X] T002 [P] Create `lang/en/settings.php` and `lang/ar/settings.php`, each returning an array with:
  - `sections.<key>.label` for `general`, `operations`, `ai_concierge`, `invoice`, `vouchers`, `notifications`, `credit_budget`, `security`;
  - `errors.moved_field` (`:field has moved to the :section settings.`);
  - `errors.mandatory_kind`;
  - `errors.unknown_field`;
  - `errors.reset_hotel_only`.
- [X] T003 [P] Create `lang/en/concierge.php` and `lang/ar/concierge.php` with `cap_holding_reply` ("Thank you for your message. A member of our team will reply to you shortly.") and `after_hours_reply` ("Our team is available again from :start. We have passed your request on and will follow up then.")

---

## Phase 2: Foundational (blocks every story)

### Migrations (dated `2026_12_09`)

- [X] T004 Create `database/migrations/2026_12_09_000001_add_settings_to_hotels_table.php`: `hotels.settings` `jsonb`, not null, default `'{}'`. `down()` drops it
- [X] T005 Create `database/migrations/2026_12_09_000002_move_hotel_settings_into_json.php`.
  - `up()`: for each hotel with a non-empty `branding`, set `settings.general.branding`. For each hotel with a non-empty `proactive_settings`, set `settings.ai_concierge.proactive` to only the keys that differ from the defaults. Inline the defaults array in the migration (a copy of today's `ProactiveSettings::defaults()`), so later changes to that class cannot break it. Then drop the `branding`, `ai_preferences` and `proactive_settings` columns.
  - `down()`: re-adds the three nullable `json` columns, empty.

### Permissions

- [X] T006 Add 12 cases to `app/Enums/Permission.php`, grouped and alphabetized with the others:
  - `AI_CONCIERGE_SETTINGS_VIEW = 'ai_concierge_settings.view'` and `_UPDATE`;
  - `GENERAL_SETTINGS_VIEW = 'general_settings.view'` and `_UPDATE`;
  - `INVOICE_SETTINGS_VIEW = 'invoice_settings.view'` and `_UPDATE`;
  - `NOTIFICATION_SETTINGS_VIEW = 'notification_settings.view'` and `_UPDATE`;
  - `OPERATIONS_SETTINGS_VIEW = 'operations_settings.view'` and `_UPDATE`;
  - `VOUCHER_SETTINGS_VIEW = 'voucher_settings.view'` and `_UPDATE`.

  Do **not** add any to `employeeDefaults()`. Add a bullet to its docblock: "Settings sections are never defaults: they change how the hotel runs and what the AI tells guests, so a hotel grants them on purpose (spec 039)".

### Catalogue, resolver, writer

- [X] T007 Create `app/Support/Settings/SettingsField.php`, a readonly value object:
  - `key`;
  - `rules` (Laravel rule array);
  - `levels` (list of `'account'|'hotel'`);
  - `inheritable` (bool);
  - `default` (mixed);
  - `column` (?string: the `hotels` column for hotel-only fields);
  - `mergeable` (bool: partial objects merged over the current value, like proactive).
- [X] T008 Create `app/Support/Settings/SettingsSection.php`, a string-backed enum. Cases: `GENERAL='general'`, `OPERATIONS='operations'`, `AI_CONCIERGE='ai_concierge'`, `INVOICE='invoice'`, `VOUCHERS='vouchers'`, `NOTIFICATIONS='notifications'`, `CREDIT_BUDGET='credit_budget'`, `SECURITY='security'`. Methods:
  - `levels()`: `CREDIT_BUDGET` and `SECURITY` are account only, `OPERATIONS` and `VOUCHERS` hotel only, the rest both;
  - `viewPermission(): ?Permission` and `updatePermission(): ?Permission`: null for `CREDIT_BUDGET` and `SECURITY`.
- [X] T009 Create `app/Support/Settings/SettingsCatalog.php` with `fields(SettingsSection): array<string, SettingsField>`, `field(SettingsSection, string): ?SettingsField` and `defaults(SettingsSection): array`.
  - In this task, register the `GENERAL` and `OPERATIONS` fields exactly as in [data-model.md](data-model.md).
  - **General**:
    - `branding`: object `primary_color` / `secondary_color` matching `/^#[0-9A-Fa-f]{6}$/`, plus `logo_path`; inheritable, mergeable, default `{}`.
    - `language`: `in:en,ar`; inheritable, default `en`.
    - `currency`: `size:3`, uppercase; hotel only, column `currency`.
    - `timezone`: `timezone`; hotel only, column `timezone`.
  - **Operations**: the five id fields, `inspection_required` and `guest_memories_enabled`, all hotel only, each with its column.
  - Later stories add their sections' fields here.
- [X] T010 Create `app/Support/Settings/HotelSettings.php`:
  - `static for(Hotel $hotel): self`, memoized in a `WeakMap` keyed by the model instance, plus `static flush(): void`.
  - It merges, for inheritable fields: `SettingsCatalog::defaults()`, then `$hotel->hotelGroup->settings[section]`, then `$hotel->settings[section]`. Mergeable objects use the same recursive merge as `ProactiveSettings::merge()`. Hotel-only fields are read from their column.
  - Methods: `get(string $dottedKey): mixed`; `section(SettingsSection): array<string, array{value: mixed, source: 'hotel'|'account'|'default', account_value?: mixed}>`; `source(string $dottedKey): string`.
  - Call `flush()` from `tests/TestCase.php` beside `TenantContext::reset()`.
- [X] T011 [P] Create `app/Support/Settings/AccountSettings.php` with `static for(HotelGroup $account): self`, which merges the catalogue defaults with `$account->settings[section]`. Methods: `get()` and `section()` (sources `account`|`default`)
- [X] T012 Create `app/Services/Settings/SettingsWriter.php` with `update(Hotel|HotelGroup $subject, SettingsSection $section, array $values, array $reset = []): void`.
  - Validate: every key is a known field of the section at that level (else 422 `settings.errors.unknown_field`); a key is not both set and reset; a reset is not for a hotel-only field (422 `settings.errors.reset_hotel_only`); values pass the field `rules`.
  - Merge mergeable objects over the current value at that level.
  - Write inheritable values into the subject's `settings` JSON at `[section][field]` (a reset unsets the key, and dotted sub-keys unset nested keys). Write hotel-only values to their column.
  - Then call `HotelSettings::flush()` and record one `settings_updated` event with `changes` for changed fields only and `context: ['level' => 'hotel'|'account', 'section' => …, 'reset' => bool]`. Nothing is recorded when nothing changed.
  - Section-specific hooks: a `SettingsSectionHandler` interface with `before(Hotel|HotelGroup $subject, array &$values): void` and `after(Hotel|HotelGroup $subject, array $from, array $to): void`, registered per section in the writer's constructor.
  - Throw `ValidationException`, so controllers return 422.
- [X] T013 Create `app/Policies/SettingsPolicy.php` using `ChecksPermissions`:
  - `view(User $user, SettingsSection $section, Hotel $hotel)`: `allows($user, $section->viewPermission(), $hotel)` when the permission is not null, else false.
  - `update(...)`: the same with `updatePermission()`.
  - `allows()` compares a record's `hotel_id`, which a `Hotel` does not have, so call it without a record and add `&& $hotel->id === $user->hotel?->id` (the hotel the request works in, spec 025).
  - `viewAccount(User $user, HotelGroup $account)`: `($user->isOwner() || $user->isAdmin()) && $user->hotel_group_id === $account->id`.
  - `updateAccount(User $user, HotelGroup $account)`: `$user->isOwner() && $user->hotel_group_id === $account->id`.

  Register it in `app/Providers/AppServiceProvider.php` with `Gate::policy(SettingsSection::class, SettingsPolicy::class)`. Controllers call `$this->authorize('view', [SettingsSection::X, $hotel])`, which resolves the policy through the enum's class.

### Readers moved onto the resolver

- [X] T014 Update `app/Models/Hotel.php`:
  - Remove `branding`, `ai_preferences` and `proactive_settings` from `$fillable` and `$casts`.
  - Add `settings` to both (`'settings' => 'array'`).
  - `proactiveSettings()` now returns `ProactiveSettings::fromArray(HotelSettings::for($this)->get('ai_concierge.proactive'))`.

  Until US2 registers the AI concierge fields, temporarily register `ai_concierge.proactive` (mergeable, inheritable, default `ProactiveSettings::defaults()`) in `SettingsCatalog`.
- [X] T015 [P] Update `app/Ai/Tools/GetHotelSettingsTool.php`. Replace the `ai_preferences` key with `ai_concierge`, built from `HotelSettings::for($hotel)->section(SettingsSection::AI_CONCIERGE)` values only (no sources). Replace `branding` reads with `HotelSettings`. Keep `withoutSecrets()`
- [X] T016 [P] Update `app/Http/Resources/HotelResource.php`: remove `branding`, `ai_preferences` and `proactive_settings` (contracts, Breaking change)
- [X] T017 Run `php artisan migrate` (not `migrate:fresh`) only after confirming `DB_DATABASE` is the dev database (memory: no `.env.testing`; a leaked terminal environment once wiped it). Then run `php artisan test tests/Feature/Recommendations tests/Feature/Core`. Fix failures caused by the resolver; failures from moved request fields are fixed in US1

**Checkpoint**: settings resolve through the catalogue, and proactive behavior is unchanged.

---

## Phase 3: User Story 1 - One settings area with account defaults that hotels inherit (Priority: P1) 🎯 MVP

**Goal**: The General and Operations sections at hotel level, all account sections readable and
writable by the owner, inheritance with sources and reset, per-section permissions, audit, and
the moved fields refused on `PUT /api/hotel`.

**Independent Test**: Quickstart Q1–Q7.

### Tests for User Story 1

- [X] T018 [P] [US1] Create `tests/Feature/Core/HotelSettingsControllerTest.php`:
  - Q1: account branding inherited with `source: account` and `account_value`; hotel override gives `hotel`; reset gives `account`; changing the account value moves only non-overriding hotels.
  - Q3: `operations_settings.view`-only employee gets 403 on `PATCH /api/settings/hotel/operations`, and the column is unchanged; an employee with `operations_settings.update` succeeds; a no-role employee gets 403 on `GET`.
  - Q5: one `settings_updated` event per write, with from/to, only changed fields, and none for a no-op.
  - The existing operational-defaults rules: another hotel's team gets 422, and changing a team clears a stranded category.
  - The inspection clock is stamped.
  - `guest_memories_toggled` is still recorded.
  - `GET /api/settings/hotel` lists only viewable sections and `permissions`.
  - Unknown section gives 404; unknown field gives 422; set-and-reset gives 422; resetting `currency` gives 422.
  - A hotel moved to another account through `App\Services\Superadmin\HotelAdministration` keeps its overrides, and its other fields follow the new account's defaults (spec edge case).
  - Proactive settings (moved from `PUT /api/hotel`): an unknown key gives 422, a merged result failing `ProactiveSettings::rules()` gives 422, and a partial update keeps the other keys.
- [X] T019 [P] [US1] Create `tests/Feature/Core/AccountSettingsControllerTest.php`:
  - Q2: owner sets `default_currency` USD; existing hotels keep EGP; a hotel created through `App\Services\Superadmin\HotelAdministration` afterwards gets USD.
  - Q4: an admin gets 200 on `GET /api/settings/account` and 403 on `PATCH`.
  - An employee gets 403 on `GET`.
  - The owner of account A cannot affect account B.
  - `settings_updated` is recorded with `level: account`.
- [X] T020 [P] [US1] Add to `tests/Feature/Core/HotelControllerTest.php` (Q7): `PUT /api/hotel/{id}` with each moved field (`branding`, `currency`, `timezone`, `ai_preferences`, `proactive_settings`, `guest_memories_enabled`, `inspection_required` and the five operational ids) gets 422 with `settings.errors.moved_field` naming the section. `name` still updates. `GET` no longer returns `branding`, `ai_preferences` or `proactive_settings`
- [X] T021 [P] [US1] Add hotel settings to `tests/Feature/Invariants/TenantIsolationTest.php` (Q6): an admin of hotel A sending `X-Hotel-Id` of hotel B (another account) gets the existing scope refusal, and B's settings JSON is unchanged
- [X] T022 [P] [US1] Add the `general_settings.*` and `operations_settings.*` endpoints to the dataset in `tests/Feature/Invariants/PermissionAuthorizationResourcesTest.php` (allowed with the permission, 403 without)

### Implementation for User Story 1

- [X] T023 [US1] Create `app/Services/Settings/Sections/OperationsSection.php` implementing `SettingsSectionHandler`, moving from `app/Http/Controllers/Core/HotelController.php` unchanged:
  - `withoutStrandedCategories()` and `invalidHousekeepingDefaults()`, run inside `TenantContext::runForHotel($hotel->id, …)` and thrown as `ValidationException`, in `before()`;
  - the `inspection_required_since` stamp, in `before()`;
  - the `guest_memories_toggled` event, in `after()`.

  Register it for `SettingsSection::OPERATIONS` in `SettingsWriter`.
- [X] T024 [US1] Create `app/Services/Settings/Sections/AiConciergeSection.php` (`SettingsSectionHandler`). In this task it only owns `proactive`: `before()` checks it with `ProactiveSettings::unknownKeys()` and validates the merged result with `ProactiveSettings::rules()`, moved unchanged from `HotelController::mergedProactiveSettings`, and throws `ValidationException`. Register it for `SettingsSection::AI_CONCIERGE`, and delete the helper from `HotelController`. US1's only AI concierge field is the temporary `proactive` registration from T014
- [X] T025 [US1] Update `app/Http/Controllers/Core/HotelController.php::update`. Before validation, refuse any of the moved fields with 422 (one message per field, `__('settings.errors.moved_field', ['field' => …, 'section' => …])`). Delete the moved helpers (`mergedProactiveSettings`, `withoutStrandedCategories`, `invalidHousekeepingDefaults`, the guest memories audit and the inspection clock), which `OperationsSection` and `AiConciergeSection` now own
- [X] T026 [P] [US1] Create `app/Http/Requests/Settings/UpdateSettingsRequest.php` with:
  - `values`: `sometimes|array`;
  - `reset`: `sometimes|array`, `reset.*`: `string`.

  `authorize()` returns `apiAuth()`. Field rules are applied by `SettingsWriter` from the catalogue.
- [X] T027 [P] [US1] Create `app/Http/Resources/Settings/SettingsSectionResource.php`. It renders `HotelSettings::section()` / `AccountSettings::section()` as the field envelope in [contracts/settings-api.md](contracts/settings-api.md) (`value`, `source`, `account_value` for inheritable fields at hotel level), plus any `extra` array a section adds
- [X] T028 [US1] Create `app/Http/Controllers/Core/HotelSettingsController.php`:
  - `index()`: every section the user may `view`, plus `permissions` (`{section: {view, update}}`); 403 when none.
  - `show(string $section)`: 404 for an unknown or account-only section.
  - `update(UpdateSettingsRequest, string $section)`.

  Each works on `resolveHotel($request->user())`, authorizes through `SettingsPolicy`, and delegates to `SettingsWriter`.
- [X] T029 [US1] Create `app/Http/Controllers/Core/AccountSettingsController.php`: `index()`, `show(string $section)` and `update(UpdateSettingsRequest, string $section)` on `$request->user()->hotelGroup`, authorized by `viewAccount` / `updateAccount`. The account `general` section also exposes `default_currency` and `default_timezone`, written to the `hotel_groups` columns (`size:3` uppercase / `timezone`) and never to hotels (FR-005a). Register these two as account-only column fields in `SettingsCatalog`
- [X] T030 [P] [US1] Create `app/Http/Controllers/Core/SettingsLogoController.php`:
  - `store(Request, string $level, string $section)` for `general` and `invoice` (invoice is registered in US2): `logo` file, `image|mimes:png,jpg,jpeg,webp|max:2048|dimensions:min_width=200,min_height=200`. It stores on the private disk under `settings/{account|hotel}/{id}/{section}-logo.{ext}`, then `SettingsWriter::update(…, ['branding' => ['logo_path' => …]])` for general or `['logo_path' => …]` for invoice.
  - `destroy()`: resets it.

  Authorized as the section update.
- [X] T031 [US1] Add routes to the tenant group in `routes/api.php`, under a comment naming spec 039:
  - `GET /settings/hotel`, `GET|PATCH /settings/hotel/{section}`, `POST|DELETE /settings/hotel/{section}/logo`;
  - `GET /settings/account`, `GET|PATCH /settings/account/{section}`, `POST|DELETE /settings/account/{section}/logo`.

  `{section}` is constrained to the enum values. Add them to `tests/Inventory/entry_points.php` unless `CrossTenantRouteTest` drives them.
- [X] T032 [US1] Update the existing tests that wrote moved fields through `PUT /api/hotel` so they use `PATCH /api/settings/hotel/{section}`, or `SettingsWriter` in setup. Files:
  - `tests/Feature/Core/OperationalDefaultsTest.php`
  - `tests/Feature/Housekeeping/HousekeepingInspectionTest.php`
  - `tests/Feature/Concierge/GuestMemoryApiTest.php`
  - `tests/Feature/Core/MultiHotelAccessTest.php`
  - `tests/Feature/Billing/ReadOnlyAccountTest.php`
  - `tests/Feature/Superadmin/ImpersonationTest.php`
  - `tests/Feature/Recommendations/ProactiveSettingsTest.php`
  - `tests/Pest.php` helpers that set `proactive_settings`, `branding` or `ai_preferences` directly (set `settings` JSON instead)

  Assertions must keep their meaning. Do not weaken them.
- [X] T033 [US1] Run `php artisan test tests/Feature/Core --parallel --processes=4`, then `tests/Feature/Housekeeping`, `tests/Feature/Concierge` and `tests/Feature/Recommendations`, until green

**Checkpoint**: US1 is independently usable. Quickstart Q1–Q7 pass.

---

## Phase 4: User Story 2 - AI concierge (with daily cap), credit budget, invoice and vouchers (Priority: P2)

**Goal**: The AI concierge section, including the daily AI message cap, the holding reply and
its notices; the owner's credit limit per hotel and alert levels; the Invoice section; the
Vouchers section with automatic voucher email.

**Independent Test**: Quickstart Q8–Q17.

### Tests for User Story 2

- [X] T034 [P] [US2] Create `tests/Feature/Concierge/DailyAiMessageCapTest.php`:
  - Q8: with cap 10, the 8th metered guest reply sends one `ai_cap.near`, to the hotel's admins and owner only, even when an employee's role holds every permission; a 9th sends none.
  - Q9: at 10, an inbound guest message does not prompt the faked `GuestConciergeAgent`, creates no `ai_messages` meter event and no credit debit, replies with the holding message (hotel text, or `concierge.cap_holding_reply` in the guest's language), opens or appends one escalation, and sends one `ai_cap.reached`; a second message is `THROTTLED`.
  - Q11: lowering the cap below today's count refuses the next message.
  - Q10, second half: `travelTo` the next local day, and the concierge replies.
  - Admin-advisor `ai_messages` events do not count.
  - The cap counts in the hotel's timezone (two hotels, different timezones).
- [X] T035 [P] [US2] Add to `tests/Feature/Recommendations/ProactiveSettingsTest.php` or a new `tests/Feature/Recommendations/ProactiveHotelCapTest.php` (Q10): a due proactive message at the hotel cap is deferred with `ProactiveSkipReason::HOTEL_DAILY_CAP` to the next local day's `milestone_time`; a proactive send counts toward the cap; skipped messages appear in the daily skipped summary
- [X] T036 [P] [US2] Create `tests/Feature/Concierge/ConciergePersonaTest.php`:
  - Q12: with `assistant_name` Layla, `tone` formal and `reply_languages` `["en","ar"]`, `GuestConciergeAgent::make(...)->instructions()` contains the persona block with the values quoted and the language rule; with nothing set, the block is absent.
  - Q13: with working hours 08:00–22:00 at 23:00 hotel time, `EscalateToHumanTool` returns `after_hours_message` (hotel text or `concierge.after_hours_reply`) and the escalation task has `assigned_to_team_id` = the handoff team; with the team deleted, the task is unassigned and the section read has `handoff_team_missing: true`; inside hours, no `after_hours_message`.
  - Validation: `assistant_name` over 60 gets 422; `greeting` over 300 gets 422; `reply_languages` `[]` gets 422; `tone` `casual` gets 422.
- [X] T037 [P] [US2] Create `tests/Feature/Billing/HotelCreditBudgetTest.php`:
  - Q15: with a 1,000-credit limit, debits to 800 send one `credit_limit.near`.
  - At 1,000:
    - an inbound guest message gets the holding message and an escalation with no AI call;
    - proactive is skipped with `HOTEL_CREDIT_LIMIT`;
    - the admin advisor and `CreateAiInsightsJob` are refused with `HotelCreditLimitReachedException` (logged by `AiRun::refused` with reason `hotel_credit_limit`);
    - another hotel of the same account still replies.
  - The owner raises the limit and the next message replies.
  - A new period resets usage.
  - An admin gets 403 on `PATCH /api/settings/account/credit_budget`.
  - A `hotel_limits` key of another account's hotel gets 422.
  - A non-owner admin reading `GET /api/settings/account/credit_budget` sees only the hotels they reach.
  - A knowledge document indexed at the limit fails with the billing-blocked failure code and sends `knowledge.blocked`.
- [X] T038 [P] [US2] Create `tests/Feature/Billing/CreditAlertLevelsTest.php` (Q16): with `alert_levels` `[50, 90]`, the credit notice is sent at 50% and 90% used, once each per period, and not at 80; with none set, today's 80 and 100 behavior is unchanged; `[0]`, `[100]` and four levels get 422
- [X] T039 [P] [US2] Create `tests/Feature/Reservations/VoucherAutoSendTest.php` (Q17):
  - With `auto_send_on_confirmation` on and a primary guest with an email, creating a confirmed reservation queues one `VoucherEmailRequest` with `request_key = 'auto-confirmation'` and `requested_by = null`.
  - A pending→confirmed change queues one.
  - confirmed→cancelled→confirmed queues no second.
  - An import (`ReservationImportContext` running) queues none.
  - A guest with no email queues none.
  - Off queues none.
  - The default template per language is read and set through the section, and `voucher_templates.is_default` changes.
- [X] T040 [P] [US2] Add to `tests/Feature/Core/HotelSettingsControllerTest.php` (Q14): Invoice `next_number` 0 gets 422; the prefix is inherited from the account; `next_number` is never inherited; a logo upload works for `invoice`
- [X] T041 [P] [US2] Add the `ai_concierge_settings.*`, `invoice_settings.*` and `voucher_settings.*` endpoints to `tests/Feature/Invariants/PermissionAuthorizationResourcesTest.php`

### AI concierge section

- [X] T042 [P] [US2] Create `app/Enums/ConciergeTone.php` (`FORMAL='formal'`, `FRIENDLY='friendly'`)
- [X] T043 [US2] Register the `AI_CONCIERGE` fields in `app/Support/Settings/SettingsCatalog.php` exactly as in [data-model.md](data-model.md), and remove the temporary `proactive` registration from T014. Every field is inheritable and at both levels unless noted:

  | Field | Rules | Default |
  |---|---|---|
  | `assistant_name` | `nullable\|string\|max:60` | null |
  | `tone` | `in:formal,friendly` | `friendly` |
  | `greeting` | `nullable\|string\|max:300` | null |
  | `sign_off` | `nullable\|string\|max:300` | null |
  | `reply_languages` | `array\|min:1`, each `in:en,ar`, distinct | `["en","ar"]` |
  | `working_hours` | `nullable\|array` with `days` (`array\|min:1`, each `integer\|between:1,7`) and `start`/`end` (`date_format:H:i`) | null |
  | `after_hours_message` | `nullable\|string\|max:500` | null |
  | `handoff_team_id` | `nullable\|uuid`; **hotel level only**, not inheritable | null |
  | `cap_holding_message` | `nullable\|string\|max:500` | null |
  | `daily_message_cap` | `nullable\|integer\|min:1` | null |
  | `proactive` | mergeable; `ProactiveSettings::rules()` applied to the merged result | `ProactiveSettings::defaults()` |
- [X] T044 [US2] Extend `app/Services/Settings/Sections/AiConciergeSection.php` (created in US1): in `before()`, `handoff_team_id` must be an active team of the hotel (read inside `runForHotel`), else 422. The proactive validation stays as US1 left it
- [X] T045 [US2] Create `app/Services/Concierge/DailyAiMessageCap.php` (research R4):
  - `cap(Hotel): ?int` reads `ai_concierge.daily_message_cap`.
  - `used(Hotel, CarbonInterface $now): int` counts `meter_events` for `hotel_id` with `occurred_at` between the hotel-local start and end of day (UTC-converted), where `feature_code = 'ai_messages'` and `source_type = (new Guest)->getMorphClass()`, or `feature_code = 'proactive_messages_sent'`.
  - `reached(Hotel, $now): bool` is `cap !== null && used >= cap`.
  - `afterSend(Hotel, $now): void`: when `cap` is set, it delivers `AiCapNotification::near` once `used >= ceil(0.8 * cap)` and `AiCapNotification::reached` once `used >= cap`, through `StaffNotices::deliver("ai-cap-near:{$hotel->id}:{$localDate}", $recipients->adminsAndOwner($hotel->id), …)` and the `ai-cap-reached:` equivalent.
- [X] T046 [US2] Add `adminsAndOwner(string $hotelId): Collection<User>` to `app/Services/Notifications/NotificationRecipients.php`: the hotel's admins plus the account owner, deduped, through `eligible()`
- [X] T047 [US2] Add to `app/Enums/NotificationKind.php`:
  - Cases: `AI_CAP_NEAR = 'ai_cap.near'`, `AI_CAP_REACHED = 'ai_cap.reached'`. Both have scope `hotel`, `permission()` null, channels `['database','mail']`, not mandatory, `hasNamedRecipient()` false, and `receivableBy()` for owner or admin.
  - A new `passesQuietHours(): bool` method, true for `mandatory()` kinds, `GUEST_ESCALATED` and `AI_CAP_REACHED` (extended in later tasks).
  - Add `ai_cap_near_title`/`_body` and `ai_cap_reached_title`/`_body` to `lang/en/notifications.php` and `lang/ar/notifications.php` (body: hotel name, used, cap; no guest text).
- [X] T048 [P] [US2] Create `app/Notifications/AiCapNotification.php` using `RoutedByKind`, with static constructors `near(Hotel, int $used, int $cap)` and `reached(...)`. `link()` is `['resource' => 'settings', 'id' => 'ai_concierge']`
- [X] T049 [US2] Update `app/Jobs/ProcessInboundWhatsAppMessageJob.php`:
  - In `replyFor()`, after the suspended check and before `generation_started_at` is stamped, for `Guest` senders with a hotel: when `DailyAiMessageCap::reached($hotel, now())`, return `$this->capReachedReply('ai-cap')`.
  - Add `capReachedReply(string $prefix)`, modelled on `creditsExhaustedReply()`:
    - escalate through `GuestRequestService::escalate($guest, $hotel, $reservation, 'The hotel reached its daily AI message limit, so the concierge did not answer. The guest wrote: '.$messageText)`;
    - return null when the Cache key `"{$prefix}-reply:{$hotel->id}:{$this->phoneNumber}:{$localDate}"` exists;
    - else return `ai_concierge.cap_holding_message` or `__('concierge.cap_holding_reply', [], $guestLocale)`.
  - Remember the key until the hotel's next local midnight, in the same place `rememberCreditsReply()` runs.
  - After the `AI_MESSAGES` metering call, call `DailyAiMessageCap::afterSend($hotel, now())` inside `$metering->safely(...)` or its own try/catch with `report()`.
- [X] T050 [US2] Update `app/Services/Proactive/ProactiveGuardrails.php` and `app/Enums/ProactiveSkipReason.php`:
  - Add `HOTEL_DAILY_CAP = 'hotel_daily_cap'` (comment: "the hotel reached its daily AI message cap (spec 039)").
  - In `check()`, after the credits check: when `DailyAiMessageCap::reached($hotel, $now)`, `deferOrExpire($message, HOTEL_DAILY_CAP, <next local day at milestone_time>)`, the same as `DAILY_CAP`.
  - In `app/Jobs/SendProactiveMessageJob.php`, after the `PROACTIVE_MESSAGES_SENT` metering, call `DailyAiMessageCap::afterSend()`.
  - Add the reason's label to `lang/en|ar/proactive.php` wherever skip reasons are labelled for the daily summary.
- [X] T051 [US2] Update `app/Ai/Agents/GuestConciergeAgent.php::instructions()`:
  - Append a `HOTEL PERSONA` block only when any persona field is set. It covers the name ("Introduce yourself as …"), tone (formal: "Use a formal, respectful register"; friendly: "Be warm and friendly"), greeting (first reply of the conversation's day) and sign-off.
  - The values are wrapped in quotes and stripped of newlines.
  - A language rule: "Reply in the guest's language when it is one of: …; otherwise reply in …" (first of `reply_languages`).
  - Read through `HotelSettings::for($this->hotel)`.
- [X] T052 [US2] Update `app/Services/GuestRequestService.php::escalate()` to accept an optional `?string $assignTeamId`, set as `assigned_to_team_id` on a **new** escalation task only, when the team exists and is active. Update `app/Ai/Tools/EscalateToHumanTool.php` to pass `HotelSettings::for($hotel)->get('ai_concierge.handoff_team_id')`. Outside `working_hours` (hotel timezone, days 1 = Monday), add `after_hours_message` to the tool result: the hotel text, or `__('concierge.after_hours_reply', ['start' => …], $guestLocale)`. Add one instruction line to the persona/escalation part of `GuestConciergeAgent`: "If an escalation result contains after_hours_message, give it to the guest as written."
- [X] T053 [US2] Add the section's read-only extras in `HotelSettingsController::show` for `ai_concierge`: `usage: {ai_messages_today: DailyAiMessageCap::used(), daily_message_cap: cap()}` and `handoff_team_missing: handoff_team_id set && team missing or inactive` (FR-021)

### Credit budget (account section, owner only)

- [X] T054 [US2] Register the `CREDIT_BUDGET` fields in `SettingsCatalog`, account level only, not inheritable:
  - `hotel_limits`: `array`, keys must be hotel ids of the account (validated in its handler), values `nullable|integer|min:1`, where null removes the key; mergeable.
  - `alert_levels`: `nullable|array|min:1|max:3`, each `integer|between:1,99`, distinct; default null, meaning `[80]`.
- [X] T055 [US2] Create `app/Services/Settings/Sections/CreditBudgetSection.php` (`before()`: refuse ids not in `$account->hotels()`, and drop null limits). Its read extras (in `AccountSettingsController::show`): `hotel_limits` as `[{hotel_id, hotel_name, limit, used}]` and `period_started_at` from `CreditStatement::periodStart()`. For a non-owner admin, `hotel_limits` lists only `$user->reachableHotelIds()` (FR-044)
- [X] T056 [US2] Create `app/Exceptions/HotelCreditLimitReachedException.php` extending `AiRefusedException`, with `reason(): 'hotel_credit_limit'` and `publicMessage()`, following `CreditsExhaustedException`. Map it in `KnowledgeDocumentFailure::forRefusal()` to the same billing-blocked failure `CreditsExhaustedException` maps to, so `IndexKnowledgeDocumentJob` fails the document as blocked by billing and `StaffNotices` sends `knowledge.blocked` (FR-047)
- [X] T057 [US2] Create `app/Services/Billing/HotelCreditBudget.php` (research R6):
  - `limit(Hotel): ?int` from `AccountSettings::for($hotel->hotelGroup)->get('credit_budget.hotel_limits')[$hotel->id] ?? null`.
  - `used(Hotel): int` is `-sum(credits)` of `credit_entries` with `hotel_group_id`, `hotel_id`, `kind = CreditEntryKind::DEBIT`, `occurred_at >= CreditStatement::periodStart($accountId)`.
  - `reached(Hotel): bool`.
  - `afterSpend(string $hotelId): void`: when a limit is set, deliver `HotelCreditLimitNotification::near` at `used >= ceil(0.8 * limit)` and `::reached` at `used >= limit`, with subjects `credit-limit-near:{hotel}:{periodKey}` and `credit-limit-reached:{hotel}:{periodKey}`, to `adminsAndOwner`.
  - Never use `CreditBalances` (`CreditsNeverBlockTest`).
- [X] T058 [US2] Update `app/Support/Ai/AiCostContext.php::for()`: in the outermost context, right after the credits check, `if ($hotel && app(HotelCreditBudget::class)->reached($hotel))` call `AiRun::refused(…, 'hotel_credit_limit')` and throw `HotelCreditLimitReachedException`
- [X] T059 [US2] Update `app/Jobs/ProcessInboundWhatsAppMessageJob.php::replyFor()`: catch `HotelCreditLimitReachedException` **before** the generic `AiRefusedException` and return `$this->capReachedReply('hotel-credit-limit')`. The Cache key for this prefix expires at the next period start, not at local midnight
- [X] T060 [US2] Update `app/Services/Proactive/ProactiveGuardrails.php`: after the credits check, skip with a new `ProactiveSkipReason::HOTEL_CREDIT_LIMIT = 'hotel_credit_limit'` (a skip, not a defer) when `HotelCreditBudget::reached($hotel)`. Add its label in `lang/en|ar/proactive.php`
- [X] T061 [US2] Update `app/Services/Billing/CreditLedger.php`: after a debit commits, call `HotelCreditBudget::afterSpend($entry->hotel_id)` for each hotel debited, beside `CreditAlerts::afterSpend()`. Use `DB::afterCommit` and never let it throw into the debit (`report()`)
- [X] T062 [US2] Update `app/Services/Billing/CreditAlerts.php`: replace the fixed 80 with the account's `credit_budget.alert_levels` (default `[80]`), each sent once per period and arm through the existing `credit_alerts` row. Keep 100 as is. Update `app/Notifications/CreditThresholdNotification.php` so a level other than 100 uses the new `credits_threshold_title`/`_body` keys with `:percent` in `lang/en|ar/billing.php`. Keep the old 80 keys working for stored notices
- [X] T063 [US2] Add to `NotificationKind`: `CREDIT_LIMIT_NEAR = 'credit_limit.near'` and `CREDIT_LIMIT_REACHED = 'credit_limit.reached'`. Both have scope `hotel`, permission null, both channels, not mandatory, and `receivableBy` for owner or admin. `CREDIT_LIMIT_REACHED` passes quiet hours. Create `app/Notifications/HotelCreditLimitNotification.php` (`RoutedByKind`, `near()`/`reached()`, no provider cost in the text) and the `lang/en|ar/notifications.php` keys

### Invoice section

- [X] T064 [US2] Register the `INVOICE` fields in `SettingsCatalog`:

  | Field | Rules | Inheritable |
  |---|---|---|
  | `number_prefix` | `nullable\|string\|max:20` | yes |
  | `next_number` | `integer\|min:1`, default 1, hotel level only | **no** (stored in the hotel's JSON) |
  | `legal_name` | `nullable\|string\|max:120` | yes |
  | `tax_id` | `nullable\|string\|max:60` | yes |
  | `footer_text` | `nullable\|string\|max:1000` | yes |
  | `logo_path` | set only through `SettingsLogoController` | yes |

  Nothing else reads these yet (FR-024).

### Vouchers section

- [X] T065 [US2] Create `app/Services/Vouchers/VoucherEmailRequests.php` with `request(Reservation $reservation, string $recipient, string $key, array $options, ?User $requestedBy): array{0: ?VoucherEmailRequest, 1: bool, 2: ?string}`. Move the transaction from `ReservationVoucherController::email()` unchanged: the lock, `findByKey`, the per-reservation daily cap, the savepoint insert, `voucher_email_requested` and the job dispatch. The per-user hourly cap applies only when `$requestedBy !== null`. Make the controller call it, with identical responses. The existing voucher tests in `tests/Feature/Reservations` must stay green
- [X] T066 [US2] Create `app/Support/Imports/ReservationImportContext.php` (a static flag with `run(callable)`, `running(): bool` and `reset()`). Wrap reservation writes in the import jobs (`PrepareReservationImportJob`/`WriteReservationImportJob`, or `ReservationImportCompleter`, wherever reservations are created or updated). Call `reset()` in `tests/TestCase.php`
- [X] T067 [US2] Register the `VOUCHERS` fields in `SettingsCatalog`, hotel level:
  - `auto_send_on_confirmation`: `boolean`, default false, stored in the hotel's JSON.
  - `default_templates`: `{en: nullable uuid, ar: nullable uuid}`, a virtual field. Create `app/Services/Settings/Sections/VouchersSection.php`, whose read and write go through `VoucherTemplateService`'s existing default-setting method (the template must be the hotel's own and of that language, else 422).
- [X] T068 [US2] Create `app/Listeners/ReservationVoucherAutoSend.php`, registered on the `Reservation` `saved` event (in `AppServiceProvider` or a model observer).
  - It acts when `status` is `confirmed` and either `wasRecentlyCreated` or `wasChanged('status')`.
  - It needs `HotelSettings::for($reservation->hotel)->get('vouchers.auto_send_on_confirmation')`, `! ReservationImportContext::running()`, `ReservationVoucherEligibility::isEligible()` and a primary guest with an email.
  - Then, after commit, it calls `VoucherEmailRequests::request($reservation, $email, 'auto-confirmation', <default options: template null, show_total false, no overrides>, null)` inside `runForHotel`.
  - Failures are reported, never thrown.
- [X] T069 [US2] Run `php artisan test tests/Feature/Concierge --parallel --processes=4`, then `tests/Feature/Recommendations`, `tests/Feature/Billing`, `tests/Feature/Reservations`, `tests/Feature/AiPlatform` and `tests/Feature/Core`, until green

**Checkpoint**: US2 works on top of US1. Quickstart Q8–Q17 pass.

---

## Phase 5: User Story 3 - Hotel notice settings, email defaults, quiet hours and language (Priority: P3)

**Goal**: Hotels turn kinds off and set email defaults (inherited from the account). Users set
quiet hours and their language, and notices follow both.

**Independent Test**: Quickstart Q18–Q23.

### Tests for User Story 3

- [X] T070 [P] [US3] Create `tests/Feature/Core/NotificationSettingsTest.php`:
  - Q18: with `task.completed` off for hotel A, completing a task in A sends nothing (`Notification::assertNothingSent` for that class) while hotel B sends.
  - Q19: turning off `billing.standing` or its email gets 422 (`settings.errors.mandatory_kind`).
  - Q20: with the hotel email default off and no user choice, the notice is database only; with the user's choice on, it is also mail.
  - The account default is inherited by a hotel and overridden by it.
  - Q22: an employee without `notification_settings.update` gets 403 on the hotel section and 200 on `PATCH /api/settings/me`.
- [X] T071 [P] [US3] Create `tests/Feature/Core/QuietHoursTest.php` (Q21): with quiet hours 22:00–07:00, at 23:00 in the notice's hotel timezone, `task.assigned` is `via()` = `['database']` and is never mailed after `travelTo` 08:00; `guest.escalated`, `ai_cap.reached` and a mandatory billing notice still include `mail`; a window spanning midnight works; equal start and end means none; an account notice uses the home hotel's timezone
- [X] T072 [P] [US3] Create `tests/Feature/Core/StaffLanguageTest.php` (Q23): a user with `locale: ar` gets an Arabic database `title`/`body` and mail subject and greeting; a user with no choice in a hotel whose `general.language` is `ar` gets Arabic; with `en`, English; `GET /api/user` returns `locale` and `locale_choice`; `PATCH /api/settings/me {language: null}` returns to the hotel default
- [X] T073 [P] [US3] Add the `notification_settings.*` endpoints to `tests/Feature/Invariants/PermissionAuthorizationResourcesTest.php`, and `PATCH /api/settings/me` to `tests/Feature/Invariants/SubscriptionRouteInventoryTest.php`

### Implementation for User Story 3

- [X] T074 [US3] Create `database/migrations/2026_12_09_000003_add_personal_settings_to_users_table.php`: `locale` `string(2)` nullable, `quiet_hours_start` `time` nullable, `quiet_hours_end` `time` nullable. Add them to `User::$fillable`
- [X] T075 [US3] Register the `NOTIFICATIONS` fields in `SettingsCatalog`, at account and hotel level, inheritable: `kinds` (mergeable), shaped `{<kind value>: {enabled?: bool, email_default?: bool}}`, for hotel-scope `NotificationKind` cases only. Create `app/Services/Settings/Sections/NotificationsSection.php`:
  - `before()` refuses unknown kinds, account-scope kinds, `enabled: false` or `email_default: false` for `mandatory()` kinds (422 `settings.errors.mandatory_kind`), and `email_default` for kinds without mail.
  - Its read renders `kinds` as the list in [contracts/settings-api.md](contracts/settings-api.md) (`kind`, `label`, `mandatory`, `has_mail`, `enabled` envelope, `email_default` envelope).
- [X] T076 [US3] Add `kindEnabled(NotificationKind): bool` (true for mandatory kinds, else `kinds.<kind>.enabled ?? true`) and `emailDefault(NotificationKind): ?bool` (`kinds.<kind>.email_default ?? $kind->emailByDefault()`) to `HotelSettings`
- [X] T077 [US3] Create `app/Services/Notifications/NotificationChannels.php`:
  - `email(User $user, NotificationKind $kind, ?string $hotelId): bool`, in this order: no mail channel gives false; mandatory gives true; the user's stored preference, when they made one; `HotelSettings::for($hotel)->emailDefault($kind)` when the hotel exists; `$kind->emailByDefault()`.
  - `inQuietHours(User $user, ?string $hotelId, CarbonInterface $now): bool`: the user's window in the timezone of that hotel, else the home hotel's, else UTC; it handles windows across midnight, and equal start and end is false.
  - Change `User::wantsEmail()` to delegate with `$hotelId = null`.
- [X] T078 [US3] Update `app/Notifications/Concerns/ChannelsByKind.php::via()`: drop `mail` unless `NotificationChannels::email($notifiable, $kind, $this->noticeHotelId())`, and drop it when `inQuietHours(...)` and not `$kind->passesQuietHours()`. Add `protected function noticeHotelId(): ?string`, which returns `method_exists($this, 'hotelId') ? $this->hotelId() : null`
- [X] T079 [US3] Update `app/Notifications/Concerns/RoutedByKind.php::routedShouldSend()`: also return false when the hotel exists and `! HotelSettings::for($hotel)->kindEnabled($this->kind())` (FR-028). Change `toMail()`'s greeting to `__('notifications.greeting', ['name' => $notifiable->name])`, and add `greeting` to `lang/en|ar/notifications.php`
- [X] T080 [US3] Make `app/Models/User.php` implement `Illuminate\Contracts\Translation\HasLocalePreference`: `preferredLocale()` returns `$this->locale`, else `HotelSettings::for($this->homeHotel())->get('general.language')`, else `config('app.locale')`. Use the stored `hotel_id`, not the request's hotel. Add `locale` (effective) and `locale_choice` (stored) to `app/Http/Resources/UserResource.php`
- [X] T081 [US3] Create `app/Http/Controllers/Core/PersonalSettingsController.php`:
  - `show()`: `language {value, source: user|hotel}`, `quiet_hours {start, end}|null`, `notification_preferences` (reuse `NotificationPreferenceController`'s list builder, extracted to a shared method or Resource).
  - `update(UpdatePersonalSettingsRequest)`: `language` `nullable|in:en,ar`, `quiet_hours` `nullable|array` with `start`/`end` `required_with:quiet_hours|date_format:H:i`. It records `settings_updated` on the user with `level: personal`.
  - Routes: `GET /settings/me`, `PATCH /settings/me` with `->withoutMiddleware('subscription_active')->middleware('not_impersonating')`.
- [X] T082 [US3] Add a test to `tests/Feature/Core/NotificationSettingsTest.php` (or the existing permission controller test) asserting that `GET /api/permissions` lists the six groups `general_settings`, `operations_settings`, `ai_concierge_settings`, `invoice_settings`, `voucher_settings` and `notification_settings`. Change `app/Http/Controllers/Core/PermissionController.php` only if they are missing
- [X] T083 [US3] Run `php artisan test tests/Feature/Core --parallel --processes=4`, then `tests/Feature/Tasks`, `tests/Feature/Concierge`, `tests/Feature/Billing` (notification tests across modules) and `tests/Feature/Reservations`, until green

**Checkpoint**: US3 works on top of US1. Quickstart Q18–Q23 pass.

---

## Phase 6: User Story 4 - Keep my account secure (Priority: P4)

**Goal**: Password change, sessions with device data, TOTP two-factor with challenge login and
owner enforcement, reset by an admin or the owner, and login alerts.

**Independent Test**: Quickstart Q24–Q30.

### Tests for User Story 4

- [X] T084 [P] [US4] Create `tests/Feature/Core/PasswordChangeTest.php` (Q24): a wrong `current_password` gets 422 with the hash unchanged; a weak password gets 422; with `sign_out_others` true, the other tokens get 401 and the current one gets 200; false keeps them; `settings_updated` is not recorded but a `password_changed` event is
- [X] T085 [P] [US4] Create `tests/Feature/Core/SessionManagementTest.php` (Q25): the login stores `ip_address`, `user_agent` and `device_name`; a later request with another IP updates `last_ip` with no extra query; the list marks `current` and excludes impersonation tokens; revoking one leaves the rest; `DELETE /api/user/sessions` keeps the current one; another user's token id gets 404
- [X] T086 [P] [US4] Create `tests/Feature/Core/TwoFactorTest.php`:
  - Q26: enroll; confirm with a valid code (generated with `Google2FA::getCurrentOtp`); login returns `two_factor_required` and a challenge with no token; `POST /api/login/two-factor` with a code issues the token; a recovery code works once and gets 422 the second time; the 6th wrong code gets 422 expired; an expired challenge (`travelTo` +6 min) gets 422.
  - Q27: when the owner requires two-factor, an admin login without it returns an enrollment-only token and `two_factor_setup_required`; `GET /api/reservation` gets 403 `two_factor_enrollment_required`; `GET /api/user` gets 200; confirming returns a full token that works; the owner is held to the rule too; employees are not; disabling two-factor as an admin then gets 409.
  - Reset: an admin resets an employee's two-factor; an admin resetting another admin gets 403; the owner can; the user gets `account.two_factor_reset`.
  - Encrypted at rest: the raw column is not the secret.
- [X] T087 [P] [US4] Create `tests/Feature/Core/LoginAlertTest.php` (Q28): the first login ever sends no alert and stores a device; the same user agent and `device_name` sends none; a new one sends one `account.login_alert` (mail) even with the user in quiet hours
- [X] T088 [P] [US4] Add to the impersonation coverage in `tests/Feature/Superadmin/ImpersonationTest.php` (Q29): every security route (`PUT /user/password`, `GET|DELETE /user/sessions`, `DELETE /user/sessions/{id}`, the two-factor routes, `DELETE /users/{user}/two-factor`) gets 403 for an impersonation token before binding. Add the writes to `tests/Feature/Invariants/SubscriptionRouteInventoryTest.php`, and assert in `tests/Feature/Billing/ReadOnlyAccountTest.php` that a password change and a session revoke work for a read-only account (Q30)

### Implementation for User Story 4

- [X] T089 [US4] Install `pragmarx/google2fa` with `composer require pragmarx/google2fa` (add `--ignore-platform-req=php` only if Composer refuses on the platform check, per project memory)
- [X] T090 [US4] Create migrations:
  - `database/migrations/2026_12_09_000004_add_two_factor_to_users_table.php`: `two_factor_secret` `text` nullable, `two_factor_recovery_codes` `text` nullable, `two_factor_confirmed_at` `timestamp` nullable.
  - `database/migrations/2026_12_09_000005_add_device_fields_to_personal_access_tokens.php`: `ip_address` and `last_ip` `string(45)` nullable, `user_agent` `string(512)` nullable, `device_name` `string(100)` nullable.
  - `database/migrations/2026_12_09_000006_create_user_devices_table.php`: `uuid id` PK, `foreignUuid user_id` constrained cascade, `char fingerprint(64)`, `string user_agent(512)` nullable, `string last_ip(45)` nullable, `timestamp first_seen_at`, `timestamp last_seen_at`, unique (`user_id`, `fingerprint`).
- [X] T091 [US4] Update `app/Models/User.php`: the two-factor columns go in `$hidden`, cast `two_factor_secret` → `encrypted`, `two_factor_recovery_codes` → `encrypted:array`, `two_factor_confirmed_at` → `datetime`, and are not fillable. Add `hasTwoFactor(): bool` (confirmed_at not null) and a `devices(): HasMany` relation. Create `app/Models/UserDevice.php` (`HasUuids`, fillable as the table, no `SoftDeletes`, docblock per plan Complexity Tracking)
- [X] T092 [US4] Create `app/Models/PersonalAccessToken.php` extending `Laravel\Sanctum\PersonalAccessToken`, with the four device columns fillable. Register it with `Sanctum::usePersonalAccessTokenModel()` in `AppServiceProvider::boot()`. Check that the impersonation token creation in `app/Services/Superadmin/Impersonation*` still works
- [X] T093 [US4] Create `app/Listeners/RecordTokenIp.php` on `Laravel\Sanctum\Events\TokenAuthenticated`: `$event->token->forceFill(['last_ip' => request()->ip()])` **without saving**. Sanctum's `updateLastUsedAt()` saves it right after (research R11). Register it and list it in `tests/Inventory/entry_points.php` if listeners are inventoried
- [X] T094 [US4] Create `app/Http/Controllers/Auth/PasswordController.php::update` with:
  - `current_password` `required|current_password:sanctum`;
  - `password` `required|confirmed` + `Password::defaults()`;
  - `sign_out_others` `boolean`.

  When `sign_out_others` is set, it deletes the other tokens (`whereKeyNot(currentAccessToken()->id)`, excluding impersonation tokens) and records `EventLogger::record($user, 'password_changed', context: ['signed_out_others' => bool])`. Route: `PUT /user/password`.
- [X] T095 [US4] Create `app/Http/Controllers/Auth/SessionController.php` and `app/Http/Resources/SessionResource.php` (`id`, `device_name`, `user_agent`, `ip_address`, `last_ip`, `last_used_at`, `created_at`, `current`):
  - `index`: the user's tokens with `impersonator_id` null.
  - `destroy(string $id)`: 404 unless it is one of the user's non-impersonation tokens.
  - `destroyOthers()`: returns `{revoked}`.

  Record `session_revoked`. Routes: `GET /user/sessions`, `DELETE /user/sessions/{id}`, `DELETE /user/sessions`.
- [X] T096 [US4] Create `app/Services/Auth/TwoFactor.php`:
  - `start(User)`: a new secret, stored unconfirmed; returns `otpauth_uri` (issuer `config('app.name')`, label the email) and `secret`; 409 when already confirmed.
  - `confirm(User, string $code)`: verifies with a window of 1, sets `two_factor_confirmed_at`, generates 8 recovery codes of 10 random characters, stores them as bcrypt hashes, and returns them once.
  - `verify(User, ?string $code, ?string $recoveryCode): bool`: a recovery code is consumed under `lockForUpdate` on the user row.
  - `regenerateCodes(User)`.
  - `disable(User)`.
  - `reset(User $target, User $actor)`: clears all three columns, records `two_factor_reset`, and sends `TwoFactorResetNotification`.

  Events recorded: `two_factor_enabled`, `two_factor_disabled`, `recovery_codes_regenerated`. They never contain the secret or codes.
- [X] T097 [US4] Create `app/Services/Auth/LoginChallenge.php`: `issue(User): string` (40 random characters; Cache key `login-challenge:{hash}` with `{user_id, attempts: 0, device_name}` for 5 minutes) and `attempt(string $challenge, callable $verify): ?User`. It increments attempts, forgets the challenge after 5 failures or on success, and returns null when missing or expired
- [X] T098 [US4] Create `app/Services/Auth/DeviceRecognition.php` with `seen(User, ?string $userAgent, ?string $deviceName, ?string $ip): void`. The fingerprint is `hash('sha256', ($userAgent ?? '').'|'.($deviceName ?? ''))`. When the user has no device rows, it inserts one with no alert. When the fingerprint is new, it inserts one and delivers `LoginAlertNotification` via `StaffNotices::deliver("login-alert:{$device->id}", $recipients->account($user), …)`. Otherwise it updates `last_seen_at` and `last_ip`
- [X] T099 [US4] Update `app/Http/Controllers/Auth/AuthenticatedSessionController.php::apiLogin`:
  - Accept `device_name` `nullable|string|max:100`.
  - After the suspension checks: when `$user->hasTwoFactor()`, return 200 `{two_factor_required: true, challenge: LoginChallenge::issue($user)}` and no token.
  - Otherwise issue the token through a shared private `issueToken($user, $request)`, which:
    - fills `ip_address`, `user_agent` and `device_name` on the new token;
    - calls `DeviceRecognition::seen()`;
    - gives abilities `['two-factor:enroll']` when the account requires two-factor for admins (`AccountSettings::for($user->hotelGroup)->get('security.require_two_factor_for_admins')`) and `($user->isAdmin() || $user->isOwner()) && ! $user->hasTwoFactor()`, adding `two_factor_setup_required: true` to the body;
    - otherwise gives `['*']`.
- [X] T100 [US4] Create `app/Http/Controllers/Auth/TwoFactorLoginController.php::store`: `challenge` `required|string`, plus `code` `required_without:recovery_code|digits:6` or `recovery_code` `required_without:code|string`. It calls `LoginChallenge::attempt()` with `TwoFactor::verify()`. 422 for a wrong code (`Invalid two-factor code.`) or an expired challenge. On success, it returns the same body as `apiLogin` through the shared token issuing. Route: public `POST /login/two-factor` beside `/login`, with `throttle:login`
- [X] T101 [US4] Create `app/Http/Controllers/Auth/TwoFactorController.php`:
  - `store` (start).
  - `confirm`: `code` `required|digits:6`. When the current token is enrollment-only, delete it, issue a full token through the shared issuing, and return it.
  - `regenerate`: `password` `required|current_password:sanctum`.
  - `destroy`: `password` `required|current_password:sanctum`; 409 when `require_two_factor_for_admins` and the user is an admin or the owner.

  Routes: `POST /user/two-factor`, `POST /user/two-factor/confirm`, `POST /user/two-factor/recovery-codes`, `DELETE /user/two-factor`.
- [X] T102 [US4] Add `resetTwoFactor(User $user)` to `app/Http/Controllers/Core/UserController.php`, authorized with `$this->authorize('update', $user)` (`UserPolicy` already limits editing admins to the owner), calling `TwoFactor::reset()`. Route: `DELETE /users/{user}/two-factor` with `not_impersonating`
- [X] T103 [US4] Create `app/Http/Middleware/EnsureTwoFactorEnrolled.php`: when the user's current token cannot do `*` (`! $request->user()->tokenCan('*')`), answer `apiResponse(__('settings.errors.two_factor_enrollment_required'), 403, ['code' => 'two_factor_enrollment_required'])`. Register the alias `two_factor_enrolled` in `bootstrap/app.php` and add it to the tenant group in `routes/api.php` right after `auth:sanctum`. Opt out (`withoutMiddleware('two_factor_enrolled')`) for `POST /logout`, `GET /user`, `POST /user/two-factor` and `POST /user/two-factor/confirm`. Add the lang key
- [X] T104 [US4] Register the `SECURITY` field in `SettingsCatalog`: `require_two_factor_for_admins`, `boolean`, account level only, default false. Give it its own route, `PATCH /settings/account/security`, declared before the generic `/settings/account/{section}` route, with `->middleware('not_impersonating')`, so the refusal comes before any other check (FR-041). Exclude `security` from the generic route's `{section}` constraint
- [X] T105 [US4] Add to `NotificationKind`:
  - `ACCOUNT_LOGIN_ALERT = 'account.login_alert'`: account scope, `['mail']`, mandatory, `hasNamedRecipient` true, `receivableBy` everyone.
  - `ACCOUNT_TWO_FACTOR_RESET = 'account.two_factor_reset'`: account scope, both channels, mandatory, named.

  Create `app/Notifications/LoginAlertNotification.php` (device, time, IP; no token) and `app/Notifications/TwoFactorResetNotification.php` using `ChannelsByKind`, with `lang/en|ar/notifications.php` keys.
- [X] T106 [US4] Add all security routes to `routes/api.php` with `->middleware('not_impersonating')`. Writes also get `->withoutMiddleware('subscription_active')`. List them in `tests/Feature/Invariants/SubscriptionRouteInventoryTest.php` and `tests/Inventory/entry_points.php` as needed
- [X] T107 [US4] Run `php artisan test tests/Feature/Core --parallel --processes=4`, then `tests/Feature/Superadmin` and `tests/Feature/Billing`, until green

**Checkpoint**: US4 works. Quickstart Q24–Q30 pass.

---

## Phase 7: Polish & Cross-Cutting Concerns

- [X] T108 [P] Create `docs/settings-api-documentation.md` from [contracts/settings-api.md](contracts/settings-api.md), with request and response examples for each section and level, the field envelope, reset, logos, personal settings and security
- [X] T109 [P] Update `docs/staff-roles-api-documentation.md` (the 12 permissions and their endpoints), `docs/notifications-api-documentation.md` (6 kinds, hotel kind settings, email default order, quiet hours, language), `docs/hotel-api-documentation.md` (removed fields), `docs/user-management-api-documentation.md` (two-factor reset, `locale`) and the auth/login section wherever it is documented (challenge, `device_name`, enrollment-only token)
- [X] T110 [P] Create `docs/latest-changes-2026-12-09.md`: the `PUT /api/hotel` breaking change with the field → section table; the `GET /api/hotel` fields removed; the login response for two-factor; new `locale` fields; the alert levels; and the new endpoints
- [X] T111 [P] Update `CLAUDE.md` access-control rule 4: replace "hotel settings" in the admin-only list with "the hotel record and account settings (including the credit budget and two-factor requirement)", and add one line under Architecture describing `SettingsCatalog`/`HotelSettings` as the only way to read inheritable settings (research R3, plan Complexity Tracking)
- [X] T112 Run the `/simplify` skill on the changed code (project memory: every spec implementation ends with it), apply its fixes, and rerun the touched module folders
- [X] T113 Run `./vendor/bin/pint` and `composer test` (full parallel run including `tests/Feature/Invariants`). Fix failures inside this feature's modules, and report any outside them instead of editing unrelated code
- [ ] T114 Hand the API changes to the frontend with the `/frontend-apply-changes` skill, when the user asks

---

## Dependencies & Execution Order

### Phase dependencies

- **Setup (Phase 1)**: none.
- **Foundational (Phase 2)**: after Setup. Blocks every story.
- **US1 (Phase 3)**: after Foundational. It provides the hotel and account endpoints that US2
  and US3 extend.
- **US2 (Phase 4)**: after US1. Its four parts (AI concierge T042–T053, credit budget
  T054–T063, invoice T064, vouchers T065–T068) are independent of each other. Credit budget
  and AI concierge both edit `ProcessInboundWhatsAppMessageJob` and `ProactiveGuardrails`, so
  do T049/T050 before T059/T060.
- **US3 (Phase 5)**: after US1. Independent of US2, except T047/T063, which add kinds that
  `passesQuietHours()` (T071) tests. Without US2, test only with existing kinds.
- **US4 (Phase 6)**:
  - Password, sessions, two-factor login and login alerts (T084–T103, T105–T106) need only
    Foundational.
  - The owner requirement (T104, part of T086/T099) needs US1's account endpoint.
- **Polish (Phase 7)**: after the stories being shipped.

### Within each story

- Tests first, and watch them fail.
- Catalogue registration, then section handler, then services, then call sites, then routes,
  then the module test run.
- `SettingsCatalog.php`, `NotificationKind.php`, `routes/api.php` and
  `ProcessInboundWhatsAppMessageJob.php` are edited by several tasks: never in parallel.

### Parallel opportunities

- T002 ∥ T003.
- T011 ∥ T010 (different files).
- T015 ∥ T016.
- All `[P]` test tasks of a story together.
- In US2, the invoice part (T064) and vouchers part (T065–T068) in parallel with the AI
  concierge part.
- In US4, T084–T088 together; T094, T095 and T098 in parallel after T090–T092.
- Polish: T108–T111 together.

## Parallel Example: User Story 2

```text
# Tests together:
T034 Concierge/DailyAiMessageCapTest.php
T036 Concierge/ConciergePersonaTest.php
T037 Billing/HotelCreditBudgetTest.php
T038 Billing/CreditAlertLevelsTest.php
T039 Reservations/VoucherAutoSendTest.php

# Then, in parallel streams:
Stream A (AI concierge): T042 → T043 → T044 → T045–T048 → T049 → T050 → T051 → T052 → T053
Stream B (vouchers):     T065 → T066 → T067 → T068
Stream C (invoice):      T064
# Then credit budget (touches the same job and guardrails as stream A): T054 → … → T063
```

## Parallel Example: User Story 4

```text
T084 PasswordChangeTest  ∥  T085 SessionManagementTest  ∥  T086 TwoFactorTest  ∥  T087 LoginAlertTest
T089 → T090 → T091 → T092, then  T094 ∥ T095 ∥ T096 ∥ T097 ∥ T098, then T099 → T100 → T101 → T102 → T103 → T104 → T105 → T106
```

## Implementation Strategy

### MVP first (User Story 1 only)

1. Phase 1 Setup, then Phase 2 Foundational.
2. Phase 3 (US1): one settings area, inheritance, permissions, audit and the breaking change.
3. **Stop and validate**: Q1–Q7, module runs, then T110 (latest-changes) so the frontend can
   switch.

### Incremental delivery

1. US1 is shippable.
2. US2, AI concierge part: the daily cap is the user's main credit control. Ship it.
3. US2, credit budget part.
4. US2, invoice and vouchers.
5. US3: notifications and language.
6. US4: security. Password and sessions can ship before two-factor.
7. Finish each increment with T112–T113. Run T114 when the user asks.

## Notes

- 114 tasks.
- Q-numbers refer to [quickstart.md](quickstart.md) scenarios. FR numbers refer to
  [spec.md](spec.md).
- [P] tasks touch different files and depend on no unfinished task.
- Stop at any checkpoint to validate a story on its own.
