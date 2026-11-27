# Research: Registration Setup Flow with Property Presets

**Feature**: 033-registration-setup-presets | **Date**: 2026-11-27

Each item is a decision the plan relies on. File references are to the code as of `d3dab6a`.

## R1. Every hotel already has default teams and categories

**Finding**: `Hotel::booted()` calls `HotelOperationalDefaults::ensure()` on `created`. Every hotel, including one made by `POST /api/register`, already has a **Housekeeping** team with **Cleaning** and **Inspection** categories, a **Maintenance** team with a **Maintenance** category, and the five hotel settings pointing at them. Constitution, Tasks section: "Every hotel MUST have a default Housekeeping team." The user's report of "no teams, no categories" predates SPEC-004 D7, or comes from the frontend not showing them.

**Decision**: presets build on these defaults. The preset catalog uses the default names (Housekeeping, Maintenance, Cleaning, Inspection, Maintenance) for those roles. No "Operations" team and no "Repair" category; spec updated. At apply time they match by name and are reported as *existing*. FR-029 therefore normally changes no setting. It only fills a setting the owner emptied before running the wizard.

**Alternatives**: replacing the defaults with preset teams (for example one "Operations" team for small hotels) would mean repointing settings and deleting default records. That breaks the constitution rule above and the "never overwrite" rule.

## R2. Where the catalog lives

**Decision**: in code, as product data. `App\Support\Setup\PresetCatalog` returns the six presets (camp was added after the first five) as plain arrays built from enums. It has no database table and no seeder. Each item has a stable key (`room_type.double`, `team.front_desk`, `task_category.housekeeping.laundry`, `staff_role.supervisor`, `activity_category.dining`), which the client uses to exclude items and to give room counts.

**Rationale**: the spec fixes the catalog for this release (super-admin editing is out of scope). In code it is versioned, reviewed and testable, the same way `Permission::employeeDefaults()` is.

**Alternatives**: a `presets` table with a seeder adds migrations, admin screens nobody asked for, and a way for the data to drift from the tests.

## R3. Where setup state is stored

**Decision**: a new table, `hotel_setups`, with one row per hotel (unique `hotel_id`), created lazily. A hotel with no row is "not completed, reminder not dismissed". Undo returns the row to `not_completed` and keeps `reminder_dismissed_at`. It does not delete the row. See [data-model.md](data-model.md).

**Rationale**: keeps a dozen setup-only columns off `hotels`, which `HotelResource` and many queries already carry. Lazy creation means no backfill (there is no production data yet, and absence already means "not completed", which satisfies the spec's assumption for older hotels).

**Alternatives**: columns on `hotels` widen a hot table, and the created-record list (up to about 1,040 ids) does not belong there. A `setup_id` foreign key on six tables means six migrations, touches unrelated models, and is only needed for undo.

## R4. How undo finds what the preset created

**Decision**: `hotel_setups.created_records` (jsonb) lists ids by kind, for example `{"room_type": [...], "room": [...], "team": [...], "task_category": [...], "staff_role": [...], "activity_category": [...]}`, (a `restored` list was planned; dropped, see R6). `settings_filled` lists the hotel setting columns the apply filled. Undo works from these ids, so renamed records are still found (spec scenario 5.4).

**Rationale**: about 40 KB at the 1,000-room cap. It is read once per undo and never queried into.

## R5. Undo blockers and how records are removed

**Decision**: undo is refused with 409 and a `blockers` list when any of these is true:
- the hotel has any reservation, task or booking, including soft-deleted ones;
- a user has a preset staff role (`users.staff_role_id`);
- a user is a member of a preset team (`users.team_id`);
- an activity points at a preset activity category;
- a room not created by the preset points at a preset room type;
- a task category not created by the preset points at a preset team.

Otherwise undo **force-deletes** the created records, children first (rooms → room types; task categories → teams; staff roles; activity categories), clears `settings_filled`, and sets the row to `not_completed`. All of this runs in one transaction under the hotel row lock (R7).

**Rationale**: force delete, not soft delete. `rooms (hotel_id, room_number)` and `teams (hotel_id, name)` are unique *including* trashed rows, so soft-deleted preset rows would collide with a re-apply. The blockers guarantee nothing references these rows. Soft-deleted reservations still hold foreign keys, so they count as blockers.

## R6. Matching existing records by name

**Decision**: an item is *existing* when a live record of the same kind and hotel has the same name, ignoring case. For task categories the team is matched too. Existing items are not created and not recorded for undo, and the preview flags them.

*Implementation finding:* teams, task categories, activity categories and rooms have **no soft deletes**, so there is no trashed team to restore and a taken room number is simply any room's number. The `restored` list planned in R4 was dropped.

Room types (`lower(name)`, live only) and staff roles (`name`, live only) have partial unique indexes, so trashed rows never collide. Activity categories and task categories have no unique index.

When a kept room type already exists, rooms are created under the existing type, and its price is not changed.

## R7. Concurrency and atomicity

**Decision**: apply, undo and dismiss run in `DB::transaction()` and start with `Hotel::whereKey($id)->lockForUpdate()->first()`, then read the `hotel_setups` row. The second of two concurrent applies waits, then sees `completed` and gets 409. The unique `hotel_setups.hotel_id` index stops two rows being created. Any exception rolls the whole apply back (FR-011).

## R8. Authorization: owner only, no new permissions

**Decision**: a `setup` ability on the existing `HotelPolicy`: `$user->isOwner()`, the hotel's `hotel_group_id` equals the user's, and the hotel is the one the request works in (`resolveHotel()`). There are no new `Permission` cases: applying a preset creates staff roles with permissions, so per CLAUDE.md ("anything that could let an employee raise their own access") it must stay outside the enum. Admins who aren't owners and employees get 403. A super admin's own token is already refused by `no_super_admin`. In an impersonation session of the owner, the stack applies unchanged and `EventLogger` records the super admin as actor.

**Alternatives**: a `hotel_setup.apply` permission would let a staff role grant itself the ability to create staff roles.

## R9. Audit volume

**Decision**: the per-row model events (Room, RoomType and StaffRole are audited through `RecordsEvents`) are paused with `EventLogger::withoutRecording()` for the bulk writes. One summary event is written per apply (`hotel_setup.applied`) and per undo (`hotel_setup.undone`) through `EventLogger::record($setup, ...)`. Its context holds the preset, the answers (`property_type`, `size`, and `facilities` joined into one comma-separated string, because context values must be single values), and the created, existing and removed counts per kind. This follows the import precedent (`WriteReservationImportJob`, `TransactionController`). Dismissing writes `hotel_setup.reminder_dismissed`.

**Rationale**: a 1,000-room apply would otherwise write over 1,000 audit rows.

## R10. Reporting setup state

**Decision**: `HotelResource` gains `setup: { status, preset, reminder_dismissed }` when the `setup` relation is loaded (`whenLoaded`). Login, `GET /user`, `GET /hotel/{id}` and the register response load it, which covers FR-003. The hotel list (`GET /hotel`) does not load it, so there is no N+1 query. The full state, including undo availability and blockers, is at `GET /api/hotel-setup`. The new key is additive, not a breaking change.

## R11. Room numbering

**Decision**: `App\Support\Setup\RoomNumberPlanner` is a pure function: (ordered room plan, format, settings, taken numbers) gives an ordered list of `{room_type_key, room_number, floor?, building?}`. The preview endpoint and apply both call it, which guarantees FR-025: the preview always matches the apply. The preview returns only first and last per type, plus a total. Taken numbers are loaded once per call (`Room::withTrashed()->pluck('room_number')` for the hotel). Limits are checked before planning: per-format settings, floors ≤ 99, blocks ≤ Z, prefix codes unique and `^[A-Z]{1,5}$`, counts 0–500, total ≤ 1,000.

## R12. Price input

**Decision**: `rooms[].price` is optional, numeric, between 0 and 99,999,999.99 (the `decimal(10,2)` column), and blank means 0. It applies only to room types the preset creates, never to an existing one (R6). Currency is the hotel's `currency`; the API does no conversion.

## R13. Room-type capacities

**Decision**: the catalog gives every room type its adult, child and maximum capacity and its beds (see [data-model.md](data-model.md#preset-catalog-data)). They satisfy `RoomTypeController`'s rule `adult + child ≤ max_occupancy`, with `adult ≥ 1`. Amenities stay empty, because they differ too much between properties to guess.

## R14. Endpoint placement and inventory

**Decision**: a new `Core\HotelSetupController` under the tenant group in `routes/api.php`. It has no route-model binding (always the request's hotel), so `CrossTenantRouteTest` has no `{id}` to swap. Each route is added to `tests/Inventory/entry_points.php` with `covered_by` naming the isolation test in `HotelSetupIsolationTest`. `not_suspended` comes from the group, so `SuspensionRouteInventoryTest` passes without changes. `not_impersonating` is not needed: no credential is created and no user is edited.

## R15. Tests and docs

**Decision**: tests go in `tests/Feature/Core/` (hotels and accounts), one file per concern: `HotelSetupCatalogTest`, `HotelSetupRecommendationTest`, `RoomNumberPlannerTest`, `HotelSetupApplyTest`, `HotelSetupUndoTest`, `HotelSetupAuthorizationTest`, `HotelSetupIsolationTest`. Docs: a new `docs/hotel-setup-api-documentation.md`, plus the `setup` key in the hotel, auth and register docs. No `latest-changes` doc, because nothing breaks. The frontend handoff follows with `/frontend-apply-changes`.
