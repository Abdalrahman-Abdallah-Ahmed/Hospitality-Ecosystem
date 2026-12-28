# Frontend changes: Super Admin Event Log (spec 054)

A new screen in the super admin area: the platform log. Nothing existing changes or breaks. The API is in
`docs/superadmin-event-log-api-documentation.md`.

## Screen

- Super admin menu: a "Platform log" item. Arabic: "سجل نشاط المنصة".
- One table, newest first, paged: time, actor, action, record, account, result.
- Show `labels.event`, never the code. Record type names come from `/filters`.
- No `actor`: show "System" when `actor_kind` is `system`; on `user.sign_in_failed`, show the subject as the account tried.
- Opening an entry shows the changed fields (`labels.fields`, `labels.values`), `context.reason` or `labels.reason`, the IP address, and the person impersonated.
- Selecting an account, person or record in a row filters by it. The account also links to its page.
- Times: `occurred_at` is UTC. Filter days are UTC, as on the super admin dashboard; say so beside the date filter.

## Filters

Account (searchable, from `GET /api/superadmin/accounts`), person, action (several), record type, result, from and to.
All other choices come from `GET /api/superadmin/event-log/filters`; keep no copy. Keep the filters in the URL.

## Reuse

The hotel's activity log screen has the same entry shape. Differences: `account` is added; `ai`, `account_wide`,
`changed_fields`, `hidden_fields` and `subject.history_url` are not sent, and there are no AI filters.
