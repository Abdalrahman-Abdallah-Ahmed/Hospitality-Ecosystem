# Frontend changes: Unified Activity Log

For a session in the frontend repository. The screen is described in
[contracts/activity-log-screen.md](contracts/activity-log-screen.md) and the data in
[contracts/event-log-api.md](contracts/event-log-api.md).

## Build

- A service, store and types for `GET /api/event-log` and `GET /api/event-log/filters`.
- The `/activity-log` screen for hotel admins: list, paging, entry details, empty, loading, error
  and no-access states. `changes` may hold plain values or lists, not only `{from, to}`.
- Filters: person, record type, action, result, from, to and "AI activity only", all kept in the URL,
  with "Clear filters". In an entry, "Filter by this record" and "Filter by this person".
- With "AI activity only" on: kind, agent and tool filters, the run and conversation filters, and an
  entry's usage, guardrails and trigger.
- An "Activity log" menu item for hotel admins.

## Remove

- The "AI Activity" menu item. `/ai-activity` becomes a redirect to `/activity-log` with the AI
  filter on, keeping `conversation` and `run`.
- The conversation page's "What the AI did" link points at the new screen, for admins only.
- The `aiActivity` service, store and types, and the unused AI activity components.

## Check

- `e2e/superadmin-hotel-lockout.spec.ts` uses the old path and endpoint.
- A new end-to-end test for the filters, the AI switch and the redirect.
- The record history panel in the guest, reservation, task and sale windows, including a
  recommendation, whose history now has guest outreach entries.

`GET /api/ai-activity` is removed, so both repositories are released together.
