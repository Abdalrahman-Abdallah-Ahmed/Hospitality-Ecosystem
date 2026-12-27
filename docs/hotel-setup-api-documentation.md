# Hotel Setup API Documentation

> **Language (spec 053):** `message` and `errors` follow the `X-Locale` header; codes and data never change. See [localization.md](localization.md).

The setup wizard a new owner sees after registering (spec 033). It recommends one of six presets from a few answers, then creates that preset's room types, teams, task categories, staff roles and activity categories in the hotel. It can also create rooms, numbered in one of five formats, with an optional price per night for each room type. An owner can undo the setup while nothing depends on it, or dismiss the reminder and set the hotel up by hand.

Defined by `App\Http\Controllers\Core\HotelSetupController`. The presets live in `App\Support\Setup\PresetCatalog`.

> **Owner only.** Every endpoint here is for the **account owner** alone, for the hotel the request works in (`X-Hotel-Id`, or the owner's default hotel). Anyone else gets `403`: another admin, an employee whatever their staff role, or a super admin's own token. A super admin can run the wizard only through an [impersonation session](superadmin-impersonation-api-documentation.md) of the owner, and the event log then names the super admin. No permission controls this: a preset creates staff roles, so the right to apply one can't be granted through a staff role.

## Base URL and headers

Served under `/api`, with the usual headers:

```http
X-API-KEY: {your_api_key}
Authorization: Bearer {login_token}
Accept: application/json
Content-Type: application/json
X-Hotel-Id: {hotel_id}        # optional; the owner's default hotel otherwise
```

Every response is `{ "message": "...", "code": 200, "body": ... }`. Validation errors return `422` with the standard `errors` object.

## Endpoints

| Method | Path | What it does |
|--------|------|--------------|
| GET | `/api/hotel-setup` | The hotel's setup state, and whether undo is available |
| GET | `/api/hotel-setup/catalog` | Questions, the six presets with what already exists in this hotel, numbering formats, limits |
| POST | `/api/hotel-setup/recommendation` | The answers in; the recommended preset out |
| POST | `/api/hotel-setup/room-preview` | A room plan in; the room numbers it would get out. Writes nothing |
| POST | `/api/hotel-setup` | Applies a preset |
| DELETE | `/api/hotel-setup` | Undoes the setup |
| POST | `/api/hotel-setup/dismiss` | "I'll set up myself": stops the reminder |

The hotel's setup state is also on the hotel object in `POST /api/register`, `POST /api/login`, `GET /api/user` and `GET /api/hotel/{id}`, as `setup` (see [The `setup` key on the hotel](#the-setup-key-on-the-hotel)).

## The wizard, screen by screen

| # | Screen | Uses |
|---|--------|------|
| 1 | What kind of property is this? (picture cards) | `catalog.questions[property_type]` |
| 2 | Tell us a bit more (**hotel only**: size and facilities) | `catalog.questions[size, facilities]` |
| 3 | Here's your setup (recommended preset, one-line summary, **Change** / **Customize**) | `recommendation`, `catalog.presets[].summary` and item lists |
| 4 | Add your rooms (count per room type, optional price per night, Automatic / Custom numbering with live preview) | `room-preview`, then `POST /api/hotel-setup` |
| — | You're all set | the apply response's `created`, `rooms` and `next_steps` |

"Skip for now" just leaves the wizard: nothing is saved until **Finish setup**. "I'll set up myself" calls `dismiss`.

---

## GET /api/hotel-setup

```json
{
  "status": "completed",
  "preset": "city_hotel",
  "reminder_dismissed": false,
  "applied_at": "2026-11-27T10:00:00.000000Z",
  "undo": { "available": false, "blockers": [ { "kind": "reservations", "count": 2 } ] }
}
```

- `status` is `not_completed` or `completed`. A hotel nobody has set up is `not_completed`, with `preset` and `applied_at` null.
- `undo.blockers` explains why undo isn't available. The kinds:

| Kind | Meaning |
|------|---------|
| `reservations` | The hotel has a reservation. Deleted ones count, because they still refer to the room types |
| `tasks` | The hotel has a task, deleted ones included |
| `bookings` | The hotel has an activity booking, deleted ones included |
| `staff_role_holders` | An employee holds a staff role the preset created |
| `team_members` | A user is a member of a team the preset created |
| `activities` | An activity is in an activity category the preset created |
| `rooms_added_by_hand` | A room added later uses a room type the preset created |
| `task_categories_added_by_hand` | A task category added later belongs to a team the preset created |

## GET /api/hotel-setup/catalog

```json
{
  "questions": [
    { "key": "property_type", "multiple": false, "required": true, "default": null,
      "options": ["hotel", "resort", "bnb", "hostel", "apartments", "camp"] },
    { "key": "size", "multiple": false, "required": true, "default": "from_21_to_80",
      "when": { "property_type": "hotel" }, "options": ["up_to_20", "from_21_to_80", "over_80"] },
    { "key": "facilities", "multiple": true, "required": false, "default": [],
      "when": { "property_type": "hotel" }, "options": ["spa", "pool_or_beach", "tours", "kids_club"] }
  ],
  "presets": [
    {
      "key": "city_hotel",
      "numbering_suggestion": "by_floor",
      "summary": { "room_types": 5, "teams": 1, "task_categories": 4, "staff_roles": 4, "activity_categories": 4 },
      "room_types": [
        { "key": "room_type.standard_double", "name": "Standard Double", "description": "...",
          "adult_capacity": 2, "child_capacity": 0, "max_occupancy": 2,
          "beds": [{ "type": "queen", "count": 1 }], "unit": "room", "prefix_code": "SDB", "exists": false }
      ],
      "teams": [
        { "key": "team.housekeeping", "name": "Housekeeping", "description": "...", "exists": true,
          "task_categories": [
            { "key": "task_category.housekeeping.cleaning", "name": "Cleaning", "description": "...", "exists": true },
            { "key": "task_category.housekeeping.laundry", "name": "Laundry", "description": "...", "exists": false }
          ] }
      ],
      "staff_roles": [ { "key": "staff_role.front_desk", "name": "Front Desk", "description": "...", "permissions": ["reservations.view", "..."], "exists": false } ],
      "activity_categories": [ { "key": "activity_category.dining", "name": "Dining", "description": "...", "exists": false } ],
      "settings": {
        "housekeeping_team_id": "team.housekeeping",
        "cleaning_task_category_id": "task_category.housekeeping.cleaning",
        "inspection_task_category_id": "task_category.housekeeping.inspection",
        "maintenance_team_id": "team.maintenance",
        "maintenance_task_category_id": "task_category.maintenance.maintenance"
      }
    }
  ],
  "numbering_formats": [
    { "key": "automatic", "settings": {} },
    { "key": "sequence", "settings": { "start": { "default": 1, "min": 1, "max": 99999 }, "pad": { "default": 0, "options": [0, 2, 3] } } },
    { "key": "by_floor", "settings": { "first_floor": { "default": 1, "min": 0, "max": 99 }, "per_floor": { "default": 20, "min": 1, "max": 99 } } },
    { "key": "type_prefix", "settings": { "codes": { "pattern": "^[A-Z]{1,5}$", "default_from": "room_types[].prefix_code" }, "pad": { "default": 2, "options": [0, 2, 3] } } },
    { "key": "building_block", "settings": { "first_block": { "default": "A", "pattern": "^[A-Z]$" }, "per_block": { "default": 20, "min": 1, "max": 999 } } }
  ],
  "limits": { "rooms_per_type": 500, "rooms_total": 1000, "max_price": 99999999.99 }
}
```

- **`exists: true`** means the hotel already has a record of that kind with that name, in English or Arabic, ignoring case (so a hotel that changed language gets no second Housekeeping team); for a task category, also under the same team. Every hotel starts with the Housekeeping team (Cleaning, Inspection) and the Maintenance team (Maintenance), so those always show as existing. Show them as "already set up", not as items to tick. They are never created twice, never left out, and never removed by undo.
- **`summary`** counts only what would be created, the items with `exists: false`.
- **`unit: "bed"`** (the hostel's dorm types) means each "room" is one bed. Label the count "beds" on screen 4.
- **Item names and descriptions are in the hotel's default language** (spec 053), not the request's: they are the names the apply will save. Show them as received. Owners can rename them later. Translate the question options, preset names and formats from their keys.

## POST /api/hotel-setup/recommendation

```json
{ "property_type": "hotel", "size": "up_to_20", "facilities": ["spa"] }
```

`200`:

```json
{ "preset": "small_hotel", "rule": "hotel_small", "reason": "Recommended because you have up to 20 rooms." }
```

The rules, first match wins:

| `rule` | When | Preset |
|--------|------|--------|
| `hostel` | Property type is `hostel` | `hostel` |
| `apartments` | Property type is `apartments` | `serviced_apartments` |
| `camp` | Property type is `camp` | `camp` |
| `resort` | Property type is `resort` | `resort` |
| `hotel_leisure` | `hotel` with at least two facilities | `resort` |
| `bnb` | Property type is `bnb` | `small_hotel` |
| `hotel_small` | `hotel` with `up_to_20` | `small_hotel` |
| `default` | Anything else | `city_hotel` |

`reason` is in the request's language (spec 053). `rule` is the code behind it, for a client that words the reason itself.

`422` when:
- `property_type` is missing or unknown;
- a `hotel` has no `size`;
- a value isn't one of the options;
- `size` or `facilities` is sent with a property type other than `hotel`.

## POST /api/hotel-setup/room-preview

The same `preset`, `exclude`, `rooms` and `numbering` fields as the apply:

```json
{
  "preset": "city_hotel",
  "exclude": [],
  "rooms": [ { "key": "room_type.standard_double", "count": 3 }, { "key": "room_type.twin", "count": 2 } ],
  "numbering": { "format": "by_floor", "settings": { "first_floor": 1, "per_floor": 2 } }
}
```

`200`:

```json
{
  "total": 5,
  "types": [
    { "key": "room_type.standard_double", "count": 3, "first": "101", "last": "201" },
    { "key": "room_type.twin", "count": 2, "first": "202", "last": "301" }
  ],
  "skipped_numbers": []
}
```

`skipped_numbers` lists the numbers left out because the hotel already uses them. The preview runs the same code as the apply, so the apply gets exactly these numbers, unless someone adds a room with one of them in between.

## POST /api/hotel-setup (apply)

```json
{
  "answers": { "property_type": "hotel", "size": "from_21_to_80", "facilities": [] },
  "preset": "city_hotel",
  "exclude": ["activity_category.meeting_rooms"],
  "rooms": [
    { "key": "room_type.standard_double", "count": 3, "price": 120 },
    { "key": "room_type.twin", "count": 2 }
  ],
  "numbering": { "format": "automatic" }
}
```

| Field | Rules |
|-------|-------|
| `answers` | Required. As in the recommendation |
| `preset` | Required. Any preset, not only the recommended one |
| `exclude` | Optional. Item keys of the chosen preset to leave out. Leaving out a team also leaves out its task categories. An item that already exists can't be left out and is ignored |
| `rooms` | Optional; leave it out for "I'll add rooms later". `key` must be a room type of the preset that isn't excluded. `count` is 0–500, and all counts together are at most 1,000. `price` is the price per night in the hotel's currency, 0–99,999,999.99; if blank, the room type is created at 0. A price applies only to a room type this apply creates, even with `count` 0 |
| `numbering` | Required when any count is above 0. `format` is one of the formats, and `settings` is checked against the limits in the catalog |

All counts at 0 is the same as adding rooms later.

`201`:

```json
{
  "setup": { "status": "completed", "preset": "city_hotel", "reminder_dismissed": false, "applied_at": "..." },
  "created": { "teams": 1, "task_categories": 4, "room_types": 5, "staff_roles": 4, "activity_categories": 3, "rooms": 5 },
  "existing": [ { "key": "team.housekeeping", "name": "Housekeeping" } ],
  "rooms": [
    { "key": "room_type.standard_double", "numbers": ["101", "102", "103"] },
    { "key": "room_type.twin", "numbers": ["104", "105"] }
  ],
  "settings_filled": [],
  "next_steps": [ { "kind": "set_prices", "room_types": ["Deluxe", "Junior Suite", "Standard Single", "Twin"] } ]
}
```

- `next_steps` kinds: `set_prices` lists the room types still at 0; `add_rooms` means no rooms were created.
- `settings_filled` lists any of the hotel's five housekeeping and maintenance settings that were empty and now point at the preset's records. A setting that is already set is never changed.
- New rooms are `available` and `clean`.

Errors:
- `409`: the hotel is already set up. Of two applies sent at once, only one succeeds.
- `422`: validation failed, or nothing is left to create (everything excluded, no rooms).

Nothing is written unless everything is.

### Room numbering

| Format | Example | Notes |
|--------|---------|-------|
| `automatic` | 101, 102, 103 … | The same as `sequence` from 101 |
| `sequence` | 1, 2, 3 … or 001, 002 … | One count across all room types |
| `by_floor` | 101–120, 201–220 … | Fills floors in order; records each room's `floor`. Fails past floor 99 |
| `type_prefix` | DBL-01, DBL-02, TWN-01 … | Each room type counts from 1. `settings.codes` maps a room type key to a code of 1–5 capital letters; the catalog's `prefix_code` is the default. Codes must differ between room types |
| `building_block` | A-101 … A-120, B-101 … | Fills blocks in order; records each room's `building`. Fails past block Z |

Rooms are always grouped by room type in catalog order. A number the hotel already uses is skipped.

## DELETE /api/hotel-setup (undo)

`200`:

```json
{
  "setup": { "status": "not_completed", "preset": null, "reminder_dismissed": false, "applied_at": null },
  "removed": { "teams": 1, "task_categories": 4, "room_types": 5, "staff_roles": 4, "activity_categories": 3, "rooms": 5 }
}
```

Undo removes exactly what the apply created, including records renamed since, and nothing else. It empties the settings the apply filled, unless the owner has changed them since, and lets the wizard run again. A dismissed reminder stays dismissed.

`409`:
- the hotel isn't set up;
- something depends on the setup. The body is `{ "blockers": [...] }`, with the kinds listed under [GET /api/hotel-setup](#get-apihotel-setup).

## POST /api/hotel-setup/dismiss

`200` returns the setup state with `reminder_dismissed: true`. Calling it again changes nothing. The owner can still apply a preset later. `409` when the hotel is already set up.

## The `setup` key on the hotel

```json
"setup": { "status": "not_completed", "preset": null, "reminder_dismissed": false, "applied_at": null }
```

Present on the hotel in `POST /api/register`, `POST /api/login` (`body.user.hotel`), `GET /api/user` (`body.hotel`) and `GET /api/hotel/{id}`. It is absent from the `GET /api/hotel` list. Offer the wizard when `status` is `not_completed`, and show the reminder only when `reminder_dismissed` is `false`.

## Audit

Each apply writes one `hotel_setup.applied` event. Its context holds:
- `preset`, `property_type`, `size`, and `facilities` (comma-separated);
- `created_<kind>` and `existing_<kind>` counts.

Undo writes `hotel_setup.undone` with `removed_<kind>` counts. Dismissing writes `hotel_setup.reminder_dismissed`. The records themselves get no event each.

## The presets

| Preset | Room types | Teams added to the defaults | Staff roles |
|--------|------------|-----------------------------|-------------|
| `small_hotel` | Single, Double, Twin, Family | Front Desk | Front Desk, Housekeeper |
| `city_hotel` | Standard Single, Standard Double, Twin, Deluxe, Junior Suite | Front Office | Front Desk, Housekeeper, Maintenance Technician, Supervisor |
| `resort` | Deluxe Room, Family Room, Junior Suite, Suite, Villa | Front Office, Guest Experience | Front Desk, Housekeeper, Maintenance Technician, Supervisor, Guest Experience |
| `hostel` | Dorm bed – mixed, Dorm bed – female only, Private Double, Private Twin | Front Desk | Front Desk, Housekeeper |
| `serviced_apartments` | Studio, One-bedroom apartment, Two-bedroom apartment | — | Front Desk, Housekeeper, Maintenance Technician |
| `camp` | Beach hut, Family hut, Chalet, Bedouin tent | Front Desk, Guest Experience | Front Desk, Housekeeper, Maintenance Technician, Guest Experience |

`camp` is a beach or desert camp, like those on the Nuweiba coast. Its huts use `mattress` beds and shared bathrooms; its activity categories are Dining, Snorkelling & diving, Desert safaris and Bedouin evenings. It suggests `sequence` numbering.

The full contents, including task categories, activity categories, capacities and each role's permissions, are in the catalog response and in `App\Support\Setup\PresetCatalog`.
