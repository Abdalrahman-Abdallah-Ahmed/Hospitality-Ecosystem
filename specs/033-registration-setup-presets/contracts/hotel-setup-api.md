# Contract: Hotel Setup API

Every route is in the tenant group of `routes/api.php`:
`api.key → auth:sanctum → throttle:api → tenant → not_suspended → hotel_choice → no_super_admin`.
Every route works on the hotel the request works in (`X-Hotel-Id` or the default). There is no hotel id in the URL.
Every response uses `apiResponse()`, so the shape is `{ message, code, body }`.

**Authorization (all routes)**: account owner only (`HotelPolicy::setup`, research R8). Anyone else gets `403`: an admin who isn't the owner, an employee, or the owner of another account.

| Method | Path | Purpose | Spec |
|--------|------|---------|------|
| GET | `/api/hotel-setup` | Setup state and whether undo is available | FR-002, FR-003, FR-032 |
| GET | `/api/hotel-setup/catalog` | Questions, presets with contents, numbering formats, defaults | FR-005, FR-008, FR-024, FR-028 |
| POST | `/api/hotel-setup/recommendation` | Answers in, recommended preset and reason out | FR-006, FR-007 |
| POST | `/api/hotel-setup/room-preview` | Room plan in, room-number preview out (writes nothing) | FR-025, FR-026 |
| POST | `/api/hotel-setup` | Apply a preset | FR-009–FR-014, FR-020–FR-023, FR-029, FR-034 |
| DELETE | `/api/hotel-setup` | Undo the setup | FR-030, FR-031, FR-033 |
| POST | `/api/hotel-setup/dismiss` | "I'll set up myself" | FR-035 |

---

## GET /api/hotel-setup

`200`
```json
{
  "status": "not_completed",
  "preset": null,
  "reminder_dismissed": false,
  "applied_at": null,
  "undo": { "available": false, "blockers": [] }
}
```
When `completed`, `undo.blockers` lists what stops an undo, for example `[{ "kind": "reservations", "count": 3 }, { "kind": "staff_role_holders", "count": 1 }]`. The kinds are `reservations`, `tasks`, `bookings`, `staff_role_holders`, `team_members`, `activities`, `rooms_added_by_hand` and `task_categories_added_by_hand`.

## GET /api/hotel-setup/catalog

`200`. Static product data, plus an `exists` flag on every item, worked out for this hotel (research R6).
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
      "summary": { "room_types": 5, "teams": 3, "task_categories": 7, "staff_roles": 4, "activity_categories": 4 },
      "room_types": [
        { "key": "room_type.standard_double", "name": "Standard Double", "adult_capacity": 2, "child_capacity": 0,
          "max_occupancy": 2, "beds": [{ "type": "queen", "count": 1 }], "unit": "room",
          "prefix_code": "SDB", "exists": false }
      ],
      "teams": [
        { "key": "team.housekeeping", "name": "Housekeeping", "exists": true,
          "task_categories": [
            { "key": "task_category.housekeeping.cleaning", "name": "Cleaning", "exists": true },
            { "key": "task_category.housekeeping.laundry", "name": "Laundry", "exists": false }
          ] }
      ],
      "staff_roles": [{ "key": "staff_role.front_desk", "name": "Front Desk", "permissions": ["reservations.view"], "exists": false }],
      "activity_categories": [{ "key": "activity_category.dining", "name": "Dining", "exists": false }],
      "settings": { "housekeeping_team_id": "team.housekeeping", "cleaning_task_category_id": "task_category.housekeeping.cleaning",
                    "inspection_task_category_id": "task_category.housekeeping.inspection",
                    "maintenance_team_id": "team.maintenance", "maintenance_task_category_id": "task_category.maintenance.maintenance" }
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
The `summary` counts only the items that would be created (`exists: false`). The `currency` is not repeated here; the client reads it from the hotel.

## POST /api/hotel-setup/recommendation

Request:
```json
{ "property_type": "hotel", "size": "up_to_20", "facilities": ["spa"] }
```
`200`
```json
{ "preset": "small_hotel", "rule": "hotel_small", "reason": "Recommended because you have up to 20 rooms." }
```
`rule` is one of `hostel`, `apartments`, `camp`, `resort`, `hotel_leisure`, `bnb`, `hotel_small` or `default` (spec, Detection rules). **The client shows the reason by translating `rule`** (English and Arabic, constitution i18n). `reason` is an English fallback only. `422` for a missing or unknown value, a missing `size` for a hotel, or `size` or `facilities` given for another property type.

## POST /api/hotel-setup/room-preview

Request (the same `preset`, `exclude`, `rooms` and `numbering` as apply):
```json
{
  "preset": "city_hotel",
  "exclude": [],
  "rooms": [ { "key": "room_type.standard_double", "count": 3 }, { "key": "room_type.twin", "count": 2 } ],
  "numbering": { "format": "by_floor", "settings": { "first_floor": 1, "per_floor": 2 } }
}
```
`200`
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
`skipped_numbers` lists numbers left out because the hotel already uses them. `422` when a setting is out of range, there are too many rooms for the floors or blocks, two room types share a prefix code, a count or the total is over the limit, or a key isn't a kept room type.

## POST /api/hotel-setup (apply)

Request:
```json
{
  "answers": { "property_type": "hotel", "size": "from_21_to_80", "facilities": [] },
  "preset": "city_hotel",
  "exclude": ["activity_category.meeting_rooms"],
  "rooms": [ { "key": "room_type.standard_double", "count": 3, "price": 120 }, { "key": "room_type.twin", "count": 2 } ],
  "numbering": { "format": "automatic", "settings": {} }
}
```
`rooms` may be omitted ("I'll add rooms later"). When it is omitted, `numbering` is ignored. A `price` on a room type with `count` 0 still sets that type's price.

`201`
```json
{
  "setup": { "status": "completed", "preset": "city_hotel", "reminder_dismissed": false, "applied_at": "2026-11-27T10:00:00Z" },
  "created": { "room_types": 5, "rooms": 5, "teams": 1, "task_categories": 5, "staff_roles": 4, "activity_categories": 3 },
  "existing": [ { "key": "team.housekeeping", "name": "Housekeeping" } ],
  "rooms": [ { "key": "room_type.standard_double", "numbers": ["101", "102", "103"] }, { "key": "room_type.twin", "numbers": ["104", "105"] } ],
  "settings_filled": [],
  "next_steps": [ { "kind": "set_prices", "room_types": ["Standard Single", "Twin", "Deluxe", "Junior Suite"] } ]
}
```
`next_steps` kinds are `set_prices` (room types still at 0) and `add_rooms` (no rooms were created).

Errors:
- `409`: setup already completed, including the loser of two concurrent applies.
- `422`: validation (see [data-model.md](../data-model.md#validation-rules-apply-request)), or nothing to create.
- `403`: not the owner.

## DELETE /api/hotel-setup (undo)

`200`
```json
{ "setup": { "status": "not_completed", "preset": null, "reminder_dismissed": false, "applied_at": null },
  "removed": { "room_types": 5, "rooms": 5, "teams": 1, "task_categories": 5, "staff_roles": 4, "activity_categories": 3 } }
```
`409` when the setup isn't completed, or when it is blocked: the body is `{ "blockers": [...] }`, as in `GET /api/hotel-setup`.

## POST /api/hotel-setup/dismiss

`200` with the `setup` object (`reminder_dismissed: true`). It is idempotent. `409` when the setup is already completed.

---

## Changed: hotel in existing responses

`HotelResource` gains a `setup` key, filled when the relation is loaded (research R10):
```json
"setup": { "status": "not_completed", "preset": null, "reminder_dismissed": false }
```
It is present in `POST /api/register`, `POST /api/login`, `GET /api/user` and `GET /api/hotel/{id}`. It is absent from `GET /api/hotel` (the list). This is an additive, non-breaking change.
