# Imports API Documentation

> **Language (spec 053):** `message` and `errors` follow the `X-Locale` header; codes and data never change. The errors of an
> import (not of a check) are in the language of the user who started it. See [localization.md](localization.md).

Rooms, activities and sales from any `.xlsx`, `.xls` or `.csv` file (spec 055): upload it, match its columns and names to the
system's, check it, import it. A file is saved whole or not at all. Reservations have
[their own import](reservations-api-documentation.md).

Standard headers and `{ message, code, body }` envelope. A super admin's own token gets `403`.

| Method | Path | Does |
| --- | --- | --- |
| `POST` | `/api/imports` | Upload a file |
| `GET` | `/api/imports?kind=rooms` | The hotel's open uploads of a kind, newest first, paginated |
| `GET` | `/api/imports/{import}` | One upload with its matching screen |
| `POST` | `/api/imports/{import}/check` | Check without saving |
| `POST` | `/api/imports/{import}/import` | Import in the background |
| `DELETE` | `/api/imports/{import}` | Discard the upload and its file |

**Permissions**: `rooms` needs `rooms.create` and `rooms.update`; `activities` needs `activities.create`
and `activities.update`; `sales` needs `sales.add`. Otherwise `403`. Another hotel's upload is `404`.
A read-only account gets `402` on every write.

## Upload

`multipart/form-data`: `kind` (required), `file` (required; xlsx, xls, csv or txt; 5 MB).
`201` with the [upload](#upload-resource). `422` `file` when it cannot be read, is empty, or has no
sheet within 5,000 rows.

## Show

Query, both optional: `sheet` (index, from 0), `header_row` (1 to 10). Default: the last confirmed
choice, then the first sheet with data and the remembered header row. `410` once expired.

## Check and import

A cell with a formula is read as its result.

Same body for both:

```json
{
  "sheet": 0,
  "header_row": 1,
  "columns": { "0": "room_number", "1": "room_type", "2": null },
  "defaults": {},
  "names": [{ "field": "room_type", "name": "DBL", "value": "0199…" }],
  "date_order": "day_first",
  "decimal_mark": "dot"
}
```

| Field | Rules |
| --- | --- |
| `columns` | required; position → field or `null` |
| `defaults` | optional; list field → value for the whole file; not together with a column for that field |
| `names` | optional; `value: null` leaves a name unmatched, also when a match is remembered |
| `date_order` | `day_first` (default) or `month_first` |
| `decimal_mark` | `dot` (default) or `comma` |

- **Check**: `200` with the upload; `result.checked_only` is `true`. Row errors are part of a `200`: the
  check worked.
- **Import**: `202` with the upload, `status: "queued"`. Poll `GET /api/imports/{import}` until
  `imported` or `failed`. The file is checked again; on any error the status is `failed`, nothing is
  saved, and `result.errors` lists every wrong row. It can then be sent again.

| Error | When |
| --- | --- |
| `422` `columns` | one message per problem: unknown position or field, a field matched twice, a required field missing |
| `422` `sheet` / `header_row` / `defaults` / `names` | out of range, more than 5,000 rows, or a value that is not the hotel's |
| `409` | `body.reason` is `import_running` while it is queued or running, `already_imported` afterwards |
| `410` | expired |

## Upload resource

```json
{
  "id": "0199…", "kind": "rooms", "file_name": "rooms.xlsx", "status": "waiting",
  "uploaded_by": { "id": "…", "name": "Sara Ali" },
  "created_at": "…", "expires_at": "…",
  "result": null,
  "screen": {
    "sheets": [{ "index": 0, "name": "Rooms", "rows": 121 }],
    "sheet": 0, "header_row": 1, "data_rows": 120,
    "rows": [["Rm", "Category", "Flr"], ["101", "DBL", "1"]],
    "columns": [{ "position": 0, "letter": "A", "header": "Rm", "samples": ["101"], "suggested_field": "room_number" }],
    "fields": [{ "key": "room_type", "label": "Room type", "required": false, "required_for_new": true,
                 "options": [{ "value": "0199…", "label": "Double Room" }] }],
    "date_order": null, "decimal_mark": null, "defaults": {}, "names": []
  }
}
```

`date_order` and `decimal_mark` are `null` until this hotel has chosen one; send `null` to use the default.
`screen` is left out of the list, and is `null` once imported. `options` is only on list fields.

## Result

```json
{
  "checked_only": true, "finished_at": "…",
  "added": 80, "updated": 0, "unchanged": 0, "skipped": 0,
  "ignored_columns": ["Notes"], "assumed": ["decimal_mark"],
  "unknown_names": [{ "field": "room_type", "name": "DBL", "rows": 40 }],
  "matched_names": [{ "field": "room_type", "name": "SGL", "value": "0199…", "label": "Single Room", "remembered": true }],
  "errors": [{ "row": 14, "column": "room_type", "message": "…" }]
}
```

- `assumed` lists what was not said in the request but used to read a matched column: `date_order`,
  `decimal_mark` or both. The screen shows it with the check.
- With errors, the counts are the rows that are fine; nothing is saved.
- `row` is the file's own row number, `null` for the file as a whole. A plan limit is a `null` row with
  `limit: { limit, max, current, hotel }`, as other limit refusals have it.
- Sales add `matched_to_guests`. Activities add `without_hours`, and `bookings_affected` after an import.

## Fields

| Kind | Fields (**required**, *required for a new record*) | A row matches an existing record by |
| --- | --- | --- |
| `rooms` | **`room_number`**, *`room_type`*, `floor`, `building` | room number, ignoring case |
| `activities` | **`name`**, *`price`*, `category`, `description`, `price_basis`, `is_active`, `available_from`, `available_until`, `audience`, `duration_days`, `daily_capacity` | name, ignoring case |
| `sales` | **`receipt_number`**, **`item`**, **`category`**, **`amount`**, **`time`** (or `date` and `clock_time`), `currency`, `room_number`, `booking_code` | receipt number: the row is skipped |

- Rooms and activities that exist are **updated**: only matched columns with a value in the row. An empty cell never clears one.
- Room status and housekeeping status are never read. A new room is available and clean.
- A new activity is active unless the file says otherwise. Prices are in the hotel's main currency; a price in the file also
  moves an activity priced in an earlier currency. Opening hours are not in the import.
- Room types and activity categories are never created: match an unknown name, or add it first.
- Two rows for one record, or a name two activities share, are errors.

## Audit and lifetime

One `hotel.rooms_imported`, `hotel.activities_imported` or `hotel.sales_imported` event per import, and each room or activity
added or changed has its own history entry. An upload lives 24 hours; its file is deleted sooner, once imported.
