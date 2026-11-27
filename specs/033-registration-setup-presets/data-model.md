# Data Model: Registration Setup Flow with Property Presets

**Feature**: 033-registration-setup-presets

There is one new table. No existing table changes. The catalog is code (research R2).

## New table: `hotel_setups`

One row per hotel, created the first time the owner applies a preset or dismisses the reminder. A hotel with no row is `not_completed` and not dismissed.

| Column | Type | Rules |
|--------|------|-------|
| `id` | uuid PK | `HasUuids` |
| `hotel_id` | uuid FK → hotels, cascade on delete | **unique**; `BelongsToHotel` |
| `status` | string | `HotelSetupStatus`: `not_completed` \| `completed` |
| `preset` | string, null | `PropertyPreset`; set while `completed` |
| `answers` | jsonb, null | `{property_type, size?, facilities[]}`; set while `completed` |
| `room_plan` | jsonb, null | `{rooms: [{key, count, price}], numbering: {format, settings}}`; set while `completed` |
| `created_records` | jsonb, null | `{<kind>: [ids]}` for `team`, `task_category`, `room_type`, `staff_role`, `activity_category`, `room` (R4) |
| `settings_filled` | jsonb, null | the hotel setting columns the apply filled, each with the id it wrote (FR-029); undo empties only those still holding that id |
| `applied_by` | uuid FK → users, null on delete | the user, or the impersonated user during a session |
| `applied_at` | timestamp, null | |
| `reminder_dismissed_at` | timestamp, null | survives undo (FR-035) |
| `created_at`, `updated_at` | timestamps | |

It has no `SoftDeletes`: the row is state, not a record people delete. Undo resets the row.

**Model**: `App\Models\HotelSetup` with `BelongsToHotel`, explicit `$fillable` and `$casts` (enums plus `array` for the jsonb columns), `$keyType = 'string'`, `$incrementing = false`. Relation `Hotel::setup(): HasOne`.

### State transitions

```text
(no row) ──apply──▶ completed ──undo──▶ not_completed ──apply──▶ completed …
   │                                         ▲
   └──dismiss──▶ not_completed (dismissed) ──┘ (apply allowed; dismissed flag kept)
```

- **apply**: allowed only when the status is not `completed`. 409 otherwise.
- **undo**: allowed only when the status is `completed` and there are no blockers (R5). 409 otherwise.
- **dismiss**: allowed when the status is `not_completed` or there is no row. It is idempotent, and 409 when `completed`.

## New enums (`app/Enums`)

| Enum | Cases |
|------|-------|
| `PropertyType` | `hotel`, `resort`, `bnb`, `hostel`, `apartments`, `camp` |
| `PropertySize` | `up_to_20`, `from_21_to_80`, `over_80` |
| `PropertyFacility` | `spa`, `pool_or_beach`, `tours`, `kids_club` |
| `PropertyPreset` | `small_hotel`, `city_hotel`, `resort`, `hostel`, `serviced_apartments`, `camp` |
| `RoomNumberingFormat` | `automatic`, `sequence`, `by_floor`, `type_prefix`, `building_block` |
| `HotelSetupStatus` | `not_completed`, `completed` |

## Records a preset writes (existing tables, unchanged)

| Kind | Table | Written fields | "Existing" when (R6) |
|------|-------|----------------|-----------------------|
| room type | `room_types` | name, description, max_occupancy, adult_capacity, child_capacity, bed_configuration, amenities `[]`, base_price (owner's price or 0), is_active `true` | live row with the same `lower(name)` |
| room | `rooms` | room_number, room_type_id, floor?, building?, status `available`, housekeeping_status `clean` | n/a: numbers are skipped instead (R11) |
| team | `teams` | name, description, is_active `true` | row with the same name (teams have no soft deletes) |
| task category | `task_categories` | name, team_id, description | live row with the same name and team |
| staff role | `staff_roles` | name, description, permissions (list of `Permission` values) | live row with the same name |
| activity category | `activity_categories` | name, slug (`Str::slug(name)`), description | live row with the same name |
| hotel settings | `hotels` | the five setting columns, only when empty (FR-029) | n/a |

## Validation rules (apply request)

- `answers.property_type` is required and must be a `PropertyType` value. `answers.size` is required when the type is `hotel` and prohibited otherwise. `answers.facilities` is an array of `PropertyFacility` values, allowed only when the type is `hotel`, and may be empty.
- `preset` is required and must be a `PropertyPreset` value. It may differ from the recommendation.
- `exclude[]` holds item keys of the chosen preset. An unknown key gets 422. Excluding a team also excludes its categories. Excluding every item that would be created, while also adding no rooms, gets 422 ("Owner unticks everything"). An existing item can't be excluded and is ignored.
- `rooms[]` holds `{key, count, price?}`. `key` must be a room type kept in the preset, `count` is an integer from 0 to 500, `price` is numeric from 0 to 99,999,999.99, and the sum of counts is at most 1,000. An omitted `rooms` means "add later", and all counts at 0 means the same.
- `numbering.format` is a `RoomNumberingFormat` value, with `numbering.settings` checked against that format's rules (see the contract).

## Preset catalog data

Capacities are written as adults/children/maximum, followed by the beds (R13). Items marked *default* already exist in every hotel (R1).

### small_hotel: Small hotel / B&B

- **Room types**: Single 1/0/1, 1 single · Double 2/0/2, 1 double · Twin 2/0/2, 2 single · Family 2/2/4, 1 double + 2 single
- **Teams → categories**: Housekeeping *(default)* → Cleaning *(default)*, Inspection *(default)* · Maintenance *(default)* → Maintenance *(default)* · Front Desk → Guest request
- **Staff roles**: Front Desk, Housekeeper
- **Activity categories**: Dining, Local tours
- **Numbering suggestion**: `sequence`

### city_hotel: City / business hotel

- **Room types**: Standard Single 1/0/1, 1 single · Standard Double 2/0/2, 1 queen · Twin 2/0/2, 2 single · Deluxe 2/0/2, 1 king · Junior Suite 2/1/3, 1 king + 1 sofa bed
- **Teams → categories**: Front Office → Guest request, Concierge · Housekeeping → Cleaning, Inspection, Laundry · Maintenance → Maintenance, Preventive maintenance
- **Staff roles**: Front Desk, Housekeeper, Maintenance Technician, Supervisor
- **Activity categories**: Dining, Airport transfer, City tours, Meeting rooms
- **Numbering suggestion**: `by_floor`

### resort: Resort

- **Room types**: Deluxe Room 2/1/3, 1 king · Family Room 2/2/4, 1 king + 2 single · Junior Suite 2/1/3, 1 king + 1 sofa bed · Suite 2/2/4, 1 king + 1 sofa bed · Villa 4/2/6, 2 king + 2 single
- **Teams → categories**: Front Office → Guest request, Concierge · Housekeeping → Cleaning, Inspection, Turndown, Laundry · Maintenance → Maintenance, Preventive maintenance, Pool & grounds · Guest Experience → Activity setup, Excursion
- **Staff roles**: Front Desk, Housekeeper, Maintenance Technician, Supervisor, Guest Experience
- **Activity categories**: Spa & wellness, Water sports, Excursions, Kids club, Dining, Fitness
- **Numbering suggestion**: `building_block`

### hostel: Hostel

- **Room types**: Dorm bed – mixed 1/0/1, 1 bunk · Dorm bed – female only 1/0/1, 1 bunk · Private Double 2/0/2, 1 double · Private Twin 2/0/2, 2 single. Both dorm types carry `unit: "bed"` in the catalog, so the client labels their count "beds".
- **Teams → categories**: Housekeeping → Cleaning, Inspection, Bed change · Maintenance → Maintenance · Front Desk → Guest request
- **Staff roles**: Front Desk, Housekeeper
- **Activity categories**: Walking tours, Social events, Pub crawls
- **Numbering suggestion**: `type_prefix` (default codes DMX, DFM, PDB, PTW)

### serviced_apartments: Serviced apartments

- **Room types**: Studio 2/0/2, 1 queen · One-bedroom apartment 2/1/3, 1 queen + 1 sofa bed · Two-bedroom apartment 4/2/6, 2 queen + 1 sofa bed
- **Teams → categories**: Housekeeping → Cleaning, Inspection, Linen change · Maintenance → Maintenance, Appliance check
- **Staff roles**: Front Desk, Housekeeper, Maintenance Technician
- **Activity categories**: Airport transfer, Grocery delivery, Local tours
- **Numbering suggestion**: `by_floor`

### camp: Camp

- **Room types**: Beach hut 2/0/2, 2 mattress · Family hut 2/2/4, 4 mattress · Chalet 2/1/3, 1 double + 1 mattress · Bedouin tent 6/0/6, 6 mattress (codes HUT, FHT, CHL, TNT)
- **Teams → categories**: Housekeeping → Cleaning, Inspection, Shared bathrooms · Maintenance → Maintenance, Beach & grounds, Power & water · Front Desk → Guest request · Guest Experience → Activity setup, Excursion
- **Staff roles**: Front Desk, Housekeeper, Maintenance Technician, Guest Experience
- **Activity categories**: Dining, Snorkelling & diving, Desert safaris, Bedouin evenings
- **Numbering suggestion**: `sequence`

### Staff role permissions (`Permission` values)

| Role | Permissions |
|------|-------------|
| Front Desk | `reservations.view`, `.create`, `.update`, `.assign_room`, `.move_room`, `.no_show`, `.voucher`, `.voucher_email` · `availability.view` · `stays.view`, `.check_in`, `.check_out` · `guests.view`, `.create`, `.update` · `bookings.view`, `.create` · `rooms.view` · `activities.view` · `conversations.view` · `dashboard.view` |
| Housekeeper | `rooms.view`, `rooms.update_housekeeping_status` · `tasks.view`, `tasks.update` |
| Maintenance Technician | `rooms.view`, `rooms.set_out_of_order` · `tasks.view`, `tasks.update` |
| Supervisor | Front Desk + `tasks.create`, `tasks.delete` · `teams.view`, `.create`, `.update`, `.delete` · `task_categories.view`, `.create`, `.update`, `.delete` · `transactions.view` · `history.view` |
| Guest Experience | `guests.view` · `conversations.view` · `activities.view`, `.create`, `.update`, `.delete` · `activity_categories.view` · `bookings.view`, `.create`, `.update`, `.update_status` · `recommendations.view`, `.update`, `.record_outcome` |

A test asserts that every value is a `Permission` case. The enum has no admin-only cases (users, staff roles, settings, advisor, usage), so FR-015 holds by construction. Spec wording such as "view and act on recommendations" deliberately excludes `recommendations.approve` and `.generate`: approving a pitch stays with admins (constitution rule 17).
