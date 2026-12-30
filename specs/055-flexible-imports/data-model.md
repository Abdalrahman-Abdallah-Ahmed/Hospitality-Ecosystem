# Data Model: Flexible Imports

One migration: `2026_12_30_000001_create_import_uploads_and_matches.php`. No change to rooms,
activities, sales or any reservation import table.

## `import_uploads` (new, `App\Models\ImportUpload`)

`BelongsToHotel`, `HasUuids`, no soft deletes: it holds hotel data that must really go.

| Column | Type | Notes |
| --- | --- | --- |
| `id` | uuid | |
| `hotel_id` | uuid | FK, cascade |
| `kind` | string | `ImportKind` |
| `uploaded_by` | uuid, null | FK users, null on delete |
| `imported_by` | uuid, null | who pressed Import |
| `file_name`, `file_path` | string | `file_path` null once the file is deleted |
| `sheets` | jsonb | `[{ name, last_row, head_rows }]`, at most 20 |
| `options` | jsonb, null | the last confirmed request: sheet, header row, columns, defaults, names, date order, decimal mark |
| `status` | string | `ImportUploadStatus` |
| `result` | jsonb, null | latest check or import |
| `expires_at` | timestamp | upload + 24 hours |
| timestamps | | |

Index: `(hotel_id, kind, expires_at)`.

### Status

```text
waiting --import--> queued --> running --> imported   (final)
   ^                                |
   +---- failed <-------------------+    failed: may be checked or imported again
```

- `waiting` / `failed` → `queued` is one conditional update, so a double click queues one job.
- `running` → `imported` commits with the imported records.
- `queued` and `running` refuse check, import and discard (`409`), and are not pruned. `imported`
  refuses check and import.

### `result`

```text
{ checked_only, finished_at,
  added, updated, unchanged, skipped,
  ignored_columns: [heading],
  assumed:         [date_order | decimal_mark],
  unknown_names:   [{ field, name, rows }],
  matched_names:   [{ field, name, value, label, remembered }],
  errors:          [{ row, column, message, limit? }],
  matched_to_guests?      sales
  without_hours?          activities
  bookings_affected? }    activities, after an import only
```

## `import_matches` (new, `App\Models\ImportMatch`)

One row per hotel and kind, unique `(hotel_id, kind)`. Saved when a check or import has a valid mapping,
whether or not its rows are.

| Column | Type | Notes |
| --- | --- | --- |
| `hotel_id`, `kind` | | |
| `header_row` | integer | |
| `columns` | jsonb | normalized heading → field, or null when left unmatched |
| `names` | jsonb | field → { name in lower case → value }; new names are added to the old ones |
| `date_order`, `decimal_mark` | string | |
| `updated_by` | uuid, null | |

## Enums

- `ImportKind`: `rooms`, `activities`, `sales`. Gives its class and its permissions.
- `ImportUploadStatus`: `waiting`, `queued`, `running`, `imported`, `failed`.

## Fields by kind

**R** required column. **N** required for a new record. **L** a list: matched by name, or one value for
the whole file.

| Kind | Fields |
| --- | --- |
| `rooms` | `room_number` R, `room_type` N L, `floor`, `building` |
| `activities` | `name` R, `price` N, `category` L, `description`, `price_basis`, `is_active`, `available_from`, `available_until`, `audience`, `duration_days`, `daily_capacity` |
| `sales` | `receipt_number` R, `item` R, `category` R L, `amount` R, `time` R, or `date` and `clock_time` in its place, `currency`, `room_number`, `booking_code` |

List values: a room type id, an activity category id, or a sale category code (never `rooms`).

## How a row is decided

| Kind | Same record when | Then |
| --- | --- | --- |
| `rooms` | same room number, trimmed, ignoring case | update, or unchanged |
| `activities` | same name, trimmed, ignoring case, not deleted | update, or unchanged; two matches are an error |
| `sales` | same receipt number, exactly | skipped |

An update sets only matched fields with a value in the row, plus whole-file values.
