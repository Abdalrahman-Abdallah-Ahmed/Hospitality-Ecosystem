---
description: "Task list for 033-registration-setup-presets"
---

# Tasks: Registration Setup Flow with Property Presets

**Input**: Design documents from `specs/033-registration-setup-presets/`

**Prerequisites**: [plan.md](plan.md), [spec.md](spec.md), [research.md](research.md), [data-model.md](data-model.md), [contracts/hotel-setup-api.md](contracts/hotel-setup-api.md), [quickstart.md](quickstart.md)

**Tests**: Included. The constitution (VIII) and CLAUDE.md require Pest feature tests, an isolation test, and owner-only authorization tests for every new tenant feature. Within each story, write the tests first and confirm they fail.

**Organization**: one phase per spec user story. Labels match the spec: US1, US1b, US2, US3, US4, US5.

**Branch**: `033-registration-setup-presets` (created from `main`).

## Format: `[ID] [P?] [Story] Description`

- **[P]**: Can run in parallel (different files, no dependencies on incomplete tasks)
- **[Story]**: The spec user story the task belongs to
- Every test file goes in `tests/Feature/Core/` and starts with `uses(RefreshDatabase::class)`. Its `beforeEach` does `putenv('API_KEY=test-api-key')` + `config(['app.api_key' => 'test-api-key'])`, and every request sends `X-API-KEY`.
- After each task: `php artisan test tests/Feature/Core --parallel --processes=4` (zero tests run counts as a failure). Run one test run at a time.

---

## Phase 1: Setup

**Purpose**: confirm the environment. There is no new dependency.

- [X] T001 Start Postgres (`docker compose -f .postgres/compose.yaml up -d`), then run `php artisan test tests/Feature/Core --parallel --processes=4` on the untouched branch to record a green baseline. If Postgres isn't reachable, stop and tell the user.

---

## Phase 2: Foundational (blocks every story)

**Purpose**: the table, enums, model, catalog, authorization and state reporting that every story uses.

- [X] T002 [P] Create the enums, each a string-backed enum with exactly these cases: `app/Enums/PropertyType.php` (`hotel`, `resort`, `bnb`, `hostel`, `apartments`), `app/Enums/PropertySize.php` (`up_to_20`, `from_21_to_80`, `over_80`), `app/Enums/PropertyFacility.php` (`spa`, `pool_or_beach`, `tours`, `kids_club`), `app/Enums/PropertyPreset.php` (`small_hotel`, `city_hotel`, `resort`, `hostel`, `serviced_apartments`), `app/Enums/RoomNumberingFormat.php` (`automatic`, `sequence`, `by_floor`, `type_prefix`, `building_block`), and `app/Enums/HotelSetupStatus.php` (`not_completed`, `completed`).
- [X] T003 Create the migration `database/migrations/2026_11_27_000001_create_hotel_setups_table.php` with these columns:
  - `id` uuid primary key.
  - `hotel_id` uuid foreign key to `hotels`, cascade on delete, **unique**.
  - `status` string, default `not_completed`.
  - `preset` string, nullable.
  - `answers`, `room_plan`, `created_records` and `settings_filled`: jsonb, all nullable.
  - `applied_by` uuid foreign key to `users`, nullable, null on delete.
  - `applied_at` timestamp, nullable.
  - `reminder_dismissed_at` timestamp, nullable.
  - timestamps.

  No soft deletes (data-model.md). Run `php artisan migrate` on the dev database only after checking `DB_DATABASE`; see the memory note on `.env` leaks.
- [X] T004 Create `app/Models/HotelSetup.php`:
  - `HasUuids`, `BelongsToHotel`, `$keyType = 'string'`, `$incrementing = false`.
  - Explicit `$fillable` for every column except `id`.
  - `$casts`: `status` → `HotelSetupStatus`, `preset` → `PropertyPreset`, the four jsonb columns → `array`, the timestamps → `datetime`.
  - `appliedBy()` BelongsTo `User`.

  Add `setup(): HasOne` to `app/Models/Hotel.php`.
- [X] T005 [P] Create `app/Support/Setup/PresetCatalog.php`. It returns the five presets from [data-model.md § Preset catalog data](data-model.md#preset-catalog-data). Each item gets a stable key:
  - room types: `room_type.<slug>`, with name, description, adult_capacity, child_capacity, max_occupancy, beds `[{type,count}]`, `unit` (`room` or `bed`) and `prefix_code`;
  - teams: `team.<slug>`, with nested task categories `task_category.<team_slug>.<slug>`;
  - staff roles: `staff_role.<slug>`, with a `list<Permission>`;
  - activity categories: `activity_category.<slug>`;
  - each preset's `settings` map and `numbering_suggestion`.

  Default items (Housekeeping, Maintenance, Cleaning, Inspection, Maintenance) use exactly those names (research R1). Add `PresetCatalog::get(PropertyPreset)` and `PresetCatalog::all()`.
- [X] T006 [P] Add `setup(User $user, Hotel $hotel): bool` to `app/Policies/HotelPolicy.php`. It is true only when `$user->isOwner()`, `$hotel->hotel_group_id === $user->hotel_group_id`, and `$hotel->id === resolveHotel($user)?->id` (research R8). Don't use `allows()` and don't add a `Permission` case, because this must stay outside the enum (CLAUDE.md, Access control, point 4).
- [X] T007 [P] Create `app/Http/Resources/HotelSetupResource.php`. It returns `status`, `preset`, `reminder_dismissed` (bool from `reminder_dismissed_at`) and `applied_at`. For a missing row it returns `not_completed`, `null`, `false`, `null`. In `app/Http/Resources/HotelResource.php`, add `'setup' => HotelSetupResource::make(...)` only when the `setup` relation is loaded (`whenLoaded`, with a null relation mapping to the not_completed shape), per contracts § Changed.
- [X] T012 Add to `tests/Feature/Core/HotelControllerTest.php` (or `AuthTest.php`, wherever the register and login responses are already tested): register returns `hotel.setup.status = not_completed`; login and `GET /user` include `hotel.setup`; `GET /hotel` items have no `setup` key. Write this test before T008 and confirm it fails.
- [X] T008 Load `hotel.setup` for the owner's hotel in these places, but not in the `GET /api/hotel` list (research R10):
  - the register response, `app/Http/Controllers/Auth/RegisterUserController.php::apiStore`;
  - the login response, `app/Http/Controllers/Auth/AuthenticatedSessionController.php`;
  - the `GET /user` closure in `routes/api.php`;
  - `HotelController::show` in `app/Http/Controllers/Core/HotelController.php`.
- [X] T009 Create `app/Http/Controllers/Core/HotelSetupController.php` with `show()`. It authorizes `setup` on `resolveHotel()`, loads the setup row, and returns `apiResponse()` with the `GET /api/hotel-setup` body (`undo.available` is `false` and `blockers` is `[]` until US5). Register `Route::get('/hotel-setup', ...)` inside the tenant group in `routes/api.php`.
- [X] T010 [P] Write `tests/Feature/Core/HotelSetupAuthorizationTest.php`. It covers:
  - the owner gets 200 on `GET /api/hotel-setup`;
  - an admin who isn't the owner gets 403;
  - an employee with every permission gets 403;
  - the owner of another account, sending `X-Hotel-Id` of this hotel, is refused;
  - a super admin's own token gets 403;
  - in an impersonation session of the owner (spec 027 helpers), apply succeeds and the `hotel_setup.applied` event's actor is the super admin, with the owner in `context.impersonated_user_id`. Add this case once T022 exists.

  Add more cases to this file as each later route is added.
- [X] T011 [P] Write `tests/Feature/Core/HotelSetupCatalogTest.php` for the catalog itself (no HTTP yet):
  - there are five presets, and every item key is unique within its preset;
  - every staff-role permission is a `Permission` case;
  - every room type has `adult_capacity >= 1` and `adult + child <= max_occupancy`;
  - every task category's team is in the same preset;
  - every `settings` value references a key in its preset.

**Checkpoint**: the table, catalog, policy and state reporting work, and the module run is green.

---

## Phase 3: User Story 1 - Apply a preset and start working (Priority: P1) 🎯 MVP

**Goal**: the owner picks a property type, gets a recommendation, and applies a preset without rooms. The hotel ends up with room types, teams, task categories, staff roles, activity categories, and housekeeping settings.

**Independent Test**: register, call recommendation, apply `city_hotel` with no `rooms`, then create a room under a new room type and a task in a new category with no other setup.

### Tests for User Story 1

- [X] T013 [P] [US1] Write `tests/Feature/Core/HotelSetupRecommendationTest.php`:
  - each card gives its preset: `hostel` → `hostel`, `apartments` → `serviced_apartments`, `resort` → `resort`, `bnb` → `small_hotel`, and `hotel` + `from_21_to_80` + no facilities → `city_hotel` (SC-003);
  - `hotel` + `up_to_20` → `small_hotel` with reason "Recommended because you have up to 20 rooms.";
  - `hotel` + `up_to_20` + `spa` + `tours` → `resort` (first match wins);
  - 422 for: a missing `property_type`, an unknown value, `hotel` with no `size`, and `size` or `facilities` sent with `hostel`.
- [X] T014 [P] [US1] Write `tests/Feature/Core/HotelSetupApplyTest.php`, US1 part:
  - applying `city_hotel` to a fresh hotel returns 201;
  - every non-default catalog item exists once in the hotel;
  - the defaults are reported under `existing`, and no duplicate Housekeeping team is created;
  - room types have `base_price` 0, `is_active` true, and the catalog capacities;
  - task categories are linked to their team;
  - each staff role's `permissions` equals the catalog list;
  - `GET /api/hotel-setup` is `completed` with preset `city_hotel`;
  - `next_steps` has `set_prices` and `add_rooms`;
  - one `hotel_setup.applied` event-log row exists, with the answers and counts in its context, and no per-row room_type or staff_role events;
  - a second apply returns 409 and creates no rows. True simultaneity is guaranteed by the hotel row lock and the unique `hotel_setups.hotel_id`; the sequential 409 test plus a test that a second `hotel_setups` row for the same hotel violates the unique index stand in for it (SC-004).
- [X] T015 [P] [US1] Add a settings test to `tests/Feature/Core/HotelSetupApplyTest.php`. Null the hotel's `cleaning_task_category_id`, then apply: the setting now points at the existing Cleaning category, and `settings_filled` lists it. Then set `maintenance_team_id` to another team before applying: it is not overwritten (FR-029). Also, after apply, a guest checkout creates a cleaning task in the Cleaning category for the Housekeeping team (US1 scenario 6; reuse the checkout setup helpers from the Reservations tests). Because this touches two modules, run `php artisan test tests/Feature/Core tests/Feature/Reservations` after it.
- [X] T016 [P] [US1] Write `tests/Feature/Core/HotelSetupIsolationTest.php`: applying in hotel A (with `X-Hotel-Id` A) leaves hotel B's room types, teams, task categories, staff roles, activity categories and setup row unchanged. `GET /api/hotel-setup` with `X-Hotel-Id` B shows B's own state. Follow the pattern of `tests/Feature/Invariants/TenantIsolationTest.php`.

### Implementation for User Story 1

- [X] T017 [P] [US1] Create `app/Support/Setup/PresetRecommender.php`. Method `recommend(PropertyType, ?PropertySize, list<PropertyFacility>): array{preset: PropertyPreset, rule: string, reason: string}`. It applies the spec's detection rules in order, using the rule keys `hostel`, `apartments`, `resort`, `hotel_leisure`, `bnb`, `hotel_small` and `default`. `hotel_leisure` fires when at least two facilities are picked. `rule` is the field the client translates (English and Arabic); `reason` is an English fallback only (contract).
- [X] T018 [P] [US1] Create `app/Http/Requests/Setup/SetupAnswersRequest.php`:
  - `property_type` required, `Rule::enum(PropertyType)`;
  - `size` `required_if:property_type,hotel`, `prohibited_unless:property_type,hotel`, `Rule::enum(PropertySize)`;
  - `facilities` `prohibited_unless:property_type,hotel`, array;
  - `facilities.*` `Rule::enum(PropertyFacility)`, distinct.
- [X] T019 [US1] Create `app/Services/HotelSetupService.php` with:
  - `existingFor(Hotel, PropertyPreset): array<string, Model>`, which matches by name per research R6: case-insensitive; task categories also by team; trashed teams found separately;
  - `catalogFor(Hotel): array`, the contract's catalog body with `exists` flags and `summary` counts of items still to create.
- [X] T020 [US1] Add `apply(Hotel, User, array $answers, PropertyPreset, list<string> $exclude): array` to `app/Services/HotelSetupService.php`. In this task `rooms` is always empty; US1b adds rooms. Inside `DB::transaction`:
  - lock the hotel with `Hotel::whereKey()->lockForUpdate()->first()`;
  - return 409 when the setup row's status is `completed`;
  - inside `EventLogger::withoutRecording`, create the kept non-existing teams (restore a trashed team of the same name and record it under `restored.team`), then task categories with their `team_id`, room types (`base_price` 0, `amenities []`, `is_active` true), staff roles, and activity categories (`slug = Str::slug(name)`);
  - fill only the empty hotel settings from the preset's `settings` map;
  - `updateOrCreate` the setup row: `completed`, preset, answers, `created_records`, `settings_filled`, `applied_by`, `applied_at`;
  - call `EventLogger::record($setup, 'applied', context: [...])` with `preset`, `property_type`, `size`, `facilities` (comma-separated string, because context values must be single values), and `created_<kind>` and `existing_<kind>` counts (FR-018);
  - for speed at 1,000 rooms, see T028;
  - return the contract's apply body, with `next_steps`.
- [X] T021 [US1] Create `app/Http/Requests/Setup/ApplySetupRequest.php`, US1 rules: `answers.*` as in T018, `preset` required `Rule::enum(PropertyPreset)`, `exclude` array, `exclude.*` string. Unknown keys for the chosen preset are rejected in `after()` with 422.
- [X] T022 [US1] In `app/Http/Controllers/Core/HotelSetupController.php` add `catalog()`, `recommend(SetupAnswersRequest)` and `apply(ApplySetupRequest)`. Each authorizes `setup` and delegates to the service or recommender. Apply returns 201, 409 or 422. Register `GET /hotel-setup/catalog`, `POST /hotel-setup/recommendation` and `POST /hotel-setup` in the tenant group in `routes/api.php`. Add these routes to the cases in `HotelSetupAuthorizationTest.php`.
- [X] T023 [US1] Add the catalog HTTP assertions to `tests/Feature/Core/HotelSetupCatalogTest.php`: on a fresh hotel, Housekeeping, Maintenance, Cleaning, Inspection and Maintenance are `exists: true`, and the `summary` counts only items to create.

**Checkpoint**: MVP. An owner can get a recommendation and apply a preset with no rooms. Module run green.

---

## Phase 4: User Story 1b - Add rooms during setup (Priority: P1)

**Goal**: optional room counts and prices per room type, five numbering formats, and a live preview that matches the apply.

**Independent Test**: apply `city_hotel` with 3 Standard Double and 2 Twin rooms and a price of 120 on Standard Double, then create a reservation on one of the new rooms.

### Tests for User Story 1b

- [X] T024 [P] [US1b] Write `tests/Feature/Core/RoomNumberPlannerTest.php`, calling the planner directly:
  - automatic: 3 + 2 rooms give 101–103 and 104–105;
  - `by_floor` with `per_floor` 2 and `first_floor` 1 gives 101, 102, 201 and 202, 301, with floors recorded;
  - `type_prefix` with DBL and TWN at pad 2 gives DBL-01…03 and TWN-01…02;
  - `building_block` with `per_block` 2 gives A-101, A-102, B-101 …, with buildings recorded;
  - `sequence` with start 1 and pad 3 gives 001…;
  - taken numbers (live or trashed) are skipped and reported;
  - errors: past floor 99, past block Z, duplicate prefix codes, a code not matching `^[A-Z]{1,5}$`, a count over 500, a total over 1,000.
- [X] T025 [P] [US1b] Add the room cases to `tests/Feature/Core/HotelSetupApplyTest.php`:
  - apply with counts creates exactly those rooms, `available` and `clean`, under the right types;
  - a room type with `price` 120 and count 0 gets `base_price` 120, and an omitted price stays 0;
  - all counts at 0 creates no rooms and `next_steps` has `add_rooms`;
  - a count on an excluded type gets 422;
  - the preview response for a plan equals the apply's `rooms` numbers (FR-025);
  - a room created by hand as `101` before apply is skipped, and the apply uses 102 onwards;
  - after apply, `POST /api/reservations` on a new room type succeeds (SC-002);
  - an apply of 1,000 rooms (for example 500 + 500) succeeds, creates 1,000 rooms with distinct numbers, and finishes in under 5 s on the test database (plan Performance Goals).

### Implementation for User Story 1b

- [X] T026 [P] [US1b] Create `app/Support/Setup/RoomNumberPlanner.php`, a pure class with no database access. `plan(list<array{key:string,count:int}> $ordered, RoomNumberingFormat, array $settings, array<string,string> $prefixCodes, list<string> $taken): list<array{key, room_number, floor?, building?}>`. Its rules:
  - automatic is a sequence from 101;
  - `by_floor` numbers rooms `floor * 100 + index`, starting a new floor after `per_floor` rooms;
  - `type_prefix` numbers each type's rooms `CODE-` + a per-type counter padded to `pad`;
  - `building_block` numbers rooms `<LETTER>-1NN`, starting a new letter after `per_block` rooms;
  - a taken number is skipped and the count carries on;
  - every limit from data-model.md and the contract's `numbering_formats` is checked: `start` 1–99999; `pad` in {0, 2, 3}; `first_floor` 0–99; `per_floor` 1–99; `per_block` 1–999; `first_block` matching `^[A-Z]$`; codes matching `^[A-Z]{1,5}$` and unique.

  It throws a validation exception with a field path on any error.
- [X] T027 [US1b] Create `app/Http/Requests/Setup/RoomPreviewRequest.php` and extend `ApplySetupRequest.php`:
  - `rooms` array, nullable;
  - `rooms.*.key` required string, a kept room type of the preset (checked in `after()`);
  - `rooms.*.count` required integer `min:0|max:500`;
  - `rooms.*.price` nullable numeric `min:0|max:99999999.99`;
  - the sum of counts at most 1,000;
  - `numbering.format` `Rule::enum(RoomNumberingFormat)`, required when any count is above 0;
  - `numbering.settings` array.
- [X] T028 [US1b] Extend `HotelSetupService::apply` in `app/Services/HotelSetupService.php`. Apply prices to the room types the preset creates (never to existing ones). Load taken numbers once with `Room::withTrashed()->where('hotel_id', ...)->pluck('room_number')`. Run the planner in catalog order, then create the rooms (under an existing type when the type exists) in one bulk insert with ids generated up front (`Str::uuid()`, `hotel_id`, `status available`, `housekeeping_status clean`, timestamps), recording their ids under `created.room`. If bulk insert is used, check that nothing listens to Room `created` events that a setup room needs; otherwise create them one by one inside `withoutRecording`. Store `room_plan`. Return the `rooms` numbers. Add `previewRooms(Hotel, PropertyPreset, exclude, rooms, numbering): array`, which returns `{total, types[{key,count,first,last}], skipped_numbers}` from the same planner call.
- [X] T029 [US1b] Add `roomPreview(RoomPreviewRequest)` to `app/Http/Controllers/Core/HotelSetupController.php` and register `POST /hotel-setup/room-preview` in `routes/api.php`. Add the route to `HotelSetupAuthorizationTest.php`.

**Checkpoint**: US1 and US1b both work. A fresh owner can take a reservation straight after setup.

---

## Phase 5: User Story 2 - Review and adjust the recommendation (Priority: P2)

**Goal**: switch presets and leave items out, with the team cascade.

**Independent Test**: recommendation is `city_hotel`; apply `resort` while excluding two items; the hotel holds the Resort items minus those two.

- [X] T030 [P] [US2] Add these cases to `tests/Feature/Core/HotelSetupApplyTest.php`:
  - applying a preset other than the recommended one is accepted;
  - excluded items aren't created;
  - excluding `team.guest_experience` also leaves out `task_category.guest_experience.*`;
  - excluding an existing default item is ignored (the Housekeeping team stays);
  - excluding every item that would be created, with no rooms, gets 422 "nothing to create";
  - an exclude key from a different preset gets 422.
- [X] T031 [US2] Implement the exclude resolution once in `app/Services/HotelSetupService.php` (`keptItems(PropertyPreset, exclude, existing)`). A team's exclusion removes its categories, an existing item can't be excluded, and the result is empty-checked. Use it in `apply`, `previewRooms` and `catalogFor`.

**Checkpoint**: the owner can correct the recommendation before applying.

---

## Phase 6: User Story 3 - Skip setup now, finish later (Priority: P3)

**Goal**: skipping keeps the hotel empty and reported as not completed; the owner can dismiss the reminder; non-owners are refused.

**Independent Test**: register, skip, sign in again (`not_completed`), dismiss (`reminder_dismissed: true`), then apply successfully.

- [X] T032 [P] [US3] Add these cases to `tests/Feature/Core/HotelSetupApplyTest.php`:
  - a fresh hotel's `GET /api/hotel-setup` is `not_completed` with `reminder_dismissed` false;
  - `POST /api/hotel-setup/dismiss` returns 200, sets `reminder_dismissed` true, and calling it again is idempotent;
  - `GET /api/user` shows `hotel.setup.reminder_dismissed` true;
  - apply after dismissing returns 201 and the setup is `completed`;
  - dismiss after completion gets 409;
  - one `hotel_setup.reminder_dismissed` event is written.
- [X] T033 [US3] Add `dismiss(Hotel, User)` to `app/Services/HotelSetupService.php`: lock the hotel; 409 when `completed`; `firstOrCreate` the row and set `reminder_dismissed_at` when it is null; record `hotel_setup.reminder_dismissed` once. Add `dismiss()` to `app/Http/Controllers/Core/HotelSetupController.php` and register `POST /hotel-setup/dismiss` in `routes/api.php`. Add the route to `HotelSetupAuthorizationTest.php`.

**Checkpoint**: skipping and dismissing both behave as the spec says.

---

## Phase 7: User Story 4 - Set up a hotel added to an existing account (Priority: P3)

**Goal**: a second hotel starts as not completed and is set up on its own.

**Independent Test**: create a second hotel in the owner's account (`POST /api/superadmin/accounts/{account}/hotels`), apply a preset to it with `X-Hotel-Id`, and check that the first hotel is unchanged.

- [X] T034 [US4] Add these cases to `tests/Feature/Core/HotelSetupIsolationTest.php`:
  - a hotel created through `POST /api/superadmin/accounts/{account}/hotels` in an account whose first hotel is `completed` reports `not_completed`;
  - the owner applies to it with `X-Hotel-Id`, and the first hotel's records and setup row are unchanged;
  - an `X-Hotel-Id` of a hotel outside the owner's account is refused.

  No production code is expected; fix `HotelPolicy::setup` only if a case fails.

**Checkpoint**: setup is once per hotel, and multi-hotel accounts behave.

---

## Phase 8: User Story 5 - Undo a wrong setup (Priority: P3)

**Goal**: undo removes exactly what the preset created while nothing depends on it.

**Independent Test**: apply `resort` with rooms, undo, check that only the defaults remain and the state is `not_completed`, then apply `small_hotel`.

### Tests for User Story 5

- [X] T035 [P] [US5] Write `tests/Feature/Core/HotelSetupUndoTest.php`:
  - undo after apply returns 200: every created id is gone (force-deleted, checked `withTrashed`), the defaults remain, filled settings are nulled, the state is `not_completed`, and `reminder_dismissed` is kept if it was set;
  - a renamed preset room type is still removed;
  - a team restored from trash at apply is soft-deleted again;
  - re-apply after undo succeeds, and the room numbers start at 101 again;
  - each blocker gives 409 with that blocker kind: a reservation (including a soft-deleted one), a task, a booking, a user holding a preset staff role, a user with `team_id` on a preset team, an activity in a preset activity category, a room created by hand under a preset room type, and a task category created by hand under a preset team;
  - `GET /api/hotel-setup` shows `undo.available` and `blockers` that match;
  - undo when not completed gets 409;
  - the `hotel_setup.undone` event's context has `preset` and `removed_<kind>` counts;
  - one `hotel_setup.undone` event with the removed counts;
  - undo in hotel A leaves hotel B untouched.

### Implementation for User Story 5

- [X] T036 [US5] Add `blockers(Hotel, HotelSetup): list<array{kind:string,count:int}>` to `app/Services/HotelSetupService.php`, following research R5. Reservations, tasks and bookings are counted `withTrashed`, scoped to the hotel. Users are counted by `staff_role_id` in the created staff roles and by `team_id` in the created plus restored teams. The others are activities by `category_id`, rooms by `room_type_id` (excluding created rooms), and task categories by `team_id` (excluding created categories). Use it in `show()` for `undo.available` and `blockers`.
- [X] T037 [US5] Add `undo(Hotel, User)` to `app/Services/HotelSetupService.php`. Inside a transaction, lock the hotel; return 409 if the setup isn't completed or blockers exist. Inside `EventLogger::withoutRecording`, force-delete, in this order, the created rooms, room types, task categories, staff roles, activity categories and teams (query `withTrashed`, scoped to the hotel), then soft-delete the restored teams. Null the `settings_filled` columns on the hotel. Reset the row: status `not_completed`; `preset`, `answers`, `room_plan`, `created_records`, `settings_filled`, `applied_by` and `applied_at` all null; keep `reminder_dismissed_at`. Record `hotel_setup.undone` with the removed counts.
- [X] T038 [US5] Add `undo()` to `app/Http/Controllers/Core/HotelSetupController.php` and register `DELETE /hotel-setup` in `routes/api.php`. Return 409 with `{blockers}` when blocked. Add the route to `HotelSetupAuthorizationTest.php`.

**Checkpoint**: every story works on its own.

---

## Phase 9: Polish & Cross-Cutting

- [X] T039 Add all seven `hotel-setup` routes to `tests/Inventory/entry_points.php`. Each gets `covered_by` with the exact `it(...)` description of the isolation test in `HotelSetupIsolationTest.php` (or `HotelSetupUndoTest.php` for DELETE), so `EntryPointInventoryTest` passes (research R14).
- [X] T040 [P] Write `docs/hotel-setup-api-documentation.md` from [contracts/hotel-setup-api.md](contracts/hotel-setup-api.md): the endpoints, bodies, errors, owner-only rule, catalog keys and numbering formats.
- [X] T041 [P] Document the new `setup` key in the hotel object: in `docs/hotel-api-documentation.md` (`GET /hotel/{id}`, not in the list), in `docs/auth-api-documentation.md` (login and `GET /user`), and in `docs/register-api-update.md` (register response). Add a short note to `docs/staff-roles-api-documentation.md` that presets create staff roles from existing permissions, with no new permission.
- [X] T042 Run `./vendor/bin/pint`, then `composer test` (the full parallel run with the invariants). Fix failures inside the changed module. Report any failure outside it to the user instead of editing unrelated code. Never edit an invariant test just to make it pass.
- [ ] T043 *(not run: needs the dev database migrated and a running server; steps 1–9 are covered by the automated tests)* Walk through [quickstart.md](quickstart.md) steps 1–9 against the dev API and confirm each expected result.
- [X] T044 Offer the user `/frontend-apply-changes` to hand the wizard (screens table in spec.md, contracts/hotel-setup-api.md) to the frontend project. Commit only when the user asks.

---

## Dependencies & Execution Order

### Phase dependencies

- **Setup (Phase 1)** blocks nothing beyond itself. It just checks the environment.
- **Foundational (Phase 2)** blocks every story. T002 must come before T003–T005, T003 before T004, and T004 before T007–T009.
- **US1 (Phase 3)** depends only on Phase 2. This is the MVP.
- **US1b (Phase 4)** depends on US1 (it extends `apply` and `ApplySetupRequest`).
- **US2 (Phase 5)** depends on US1 (exclude resolution inside `apply`). It is independent of US1b.
- **US3 (Phase 6)** depends only on Phase 2, plus US1 for the "apply after dismiss" case.
- **US4 (Phase 7)** depends on US1.
- **US5 (Phase 8)** depends on US1. Its room blockers and rooms tests need US1b.
- **Polish (Phase 9)** comes after every story it documents.

### Story completion order

```text
Phase 2 ──▶ US1 ──┬──▶ US1b ──▶ US5
                  ├──▶ US2
                  ├──▶ US3
                  └──▶ US4
```

### Within each story

Tests first and failing → support classes → service → request → controller and route → authorization test cases added.

## Parallel Examples

- **Phase 2**: T002, then T005, T006, T007, T010 and T011 together (separate files).
- **US1**: T013, T014, T015 and T016 (tests) together; then T017 and T018 together, then T019 → T020 → T021 → T022.
- **US1b**: T024 and T025 together; T026 alongside T027.
- **After US1**: US2 (T030–T031), US3 (T032–T033) and US4 (T034) can proceed in parallel. They touch the same `HotelSetupApplyTest.php` and service, so give each one its own block of tests and methods.
- **Polish**: T040 and T041 together.

## Implementation Strategy

1. **MVP**: Phases 1–3 (US1). The owner applies a preset and the empty-account problem is solved for room types, teams, categories and roles. Stop and validate with the module run.
2. **Add US1b**: rooms and prices make reservations possible straight away, which is the next biggest gap.
3. **Add US2 + US3 + US4**: adjusting, skipping and dismissing, and multi-hotel. These are small.
4. **Add US5**: undo.
5. **Polish**: inventory, docs, full `composer test`, quickstart, frontend handoff.

## Notes

- **Requirement coverage**:
  - FR-001–FR-004: T008, T009, T033;
  - FR-005–FR-008, FR-028: T005, T017–T023;
  - FR-009: T031;
  - FR-010–FR-015, FR-029: T020;
  - FR-016: T006 and T010;
  - FR-017: T016;
  - FR-018: T020;
  - FR-019: unchanged existing screens;
  - FR-020–FR-027, FR-034: T026–T029;
  - FR-030–FR-033: T036–T038;
  - FR-035: T033.
- Don't add a `Permission` case and don't edit `PermissionAuthorizationResourcesTest`: the feature is owner-only by design (research R8).
- Never edit a shipped migration.
