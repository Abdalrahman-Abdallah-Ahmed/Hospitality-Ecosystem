# Latest changes: 2026-12-30

## Imports of rooms, activities and sales from any spreadsheet (spec 055)

Reference: [imports-api-documentation.md](imports-api-documentation.md).

### Breaking

- `POST /api/sales/import` is removed. Upload the file to `POST /api/imports` with `kind: "sales"`, then import it. The
  template (`GET /api/sales/import/template`) is unchanged and arrives matched.

### New

- `/api/imports`: upload, match columns and names, check, import in the background. For `rooms` (`rooms.create` and
  `rooms.update`), `activities` (`activities.create` and `activities.update`) and `sales` (`sales.add`). No new permission.
- Rooms and activities that already exist are updated from the file.
- Events `hotel.rooms_imported` and `hotel.activities_imported`.

### Behaviour to know

- A sale's time such as `10/09/2026 15:00` used to be refused. It is now read day first, unless the user says month first,
  and the check says so.
- The reservation import is unchanged.

### Deploy

One migration, two new tables. Deploy together with the dashboard: the old sales import screen stops working. Imports run on
the existing `imports` queue worker.
