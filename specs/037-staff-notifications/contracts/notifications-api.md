# Contract: Notifications API (spec 037)

All routes are under `/api`, behind the hotel route stack (`api.key`, `auth:sanctum`,
`tenant`, …, `no_super_admin`). They are open to any signed-in hotel user, for their own
data only. No staff-role permission is needed (FR-030).

## GET /notifications (changed, additive)

Query, adding to spec 035's `unread`, `page` and `per_page`:

| Param | Rules |
|---|---|
| `hotel_id` | uuid, optional. Only that hotel's notices. A hotel the user cannot reach gives an empty list, not an error. |
| `kind` | optional; one `NotificationKind` value, else `422`. Matches every stored type of that kind (e.g. `billing.standing` matches `billing.grace_started`). |

The list hides notices of hotels the user can no longer reach. Account-level notices
(`hotel_id: null`) are always shown.

Item shape (new fields: `kind`, `hotel_id`, `link`; `type` stays the stored type):

```json
{
  "id": "…",
  "type": "guest.escalated",
  "kind": "guest.escalated",
  "title": "A guest needs a person",
  "body": "Sara Ali asked for staff help at Nile View Hotel.",
  "hotel_id": "…",
  "link": { "resource": "tasks", "id": "…" },
  "data": { "reason": "…" },
  "read_at": null,
  "created_at": "2026-12-06T09:14:00+00:00"
}
```

`meta.unread_count` follows the same visibility and filters.

## GET /notification-preferences (new) → 200

The kinds the user can receive with their current permissions and role
(`NotificationKind::receivableBy`), in catalogue order.

```json
{
  "message": "Notification preferences fetched successfully.",
  "code": 200,
  "body": [
    { "kind": "task.assigned", "channels": ["database", "mail"], "email": true, "email_default": true, "mandatory": false },
    { "kind": "reservation.whatsapp_created", "channels": ["database", "mail"], "email": false, "email_default": false, "mandatory": false },
    { "kind": "insights.ready", "channels": ["database"], "email": null, "email_default": null, "mandatory": false },
    { "kind": "billing.standing", "channels": ["database", "mail"], "email": true, "email_default": true, "mandatory": true }
  ]
}
```

`email` is null for kinds with no mail channel.

## PUT /notification-preferences (new) → 200

Middleware: `withoutMiddleware('subscription_active')` (a read-only account may change it)
and `not_impersonating` (a support session gets `403`).

```json
{ "preferences": [ { "kind": "task.overdue", "email": false } ] }
```

| Rule | Error |
|---|---|
| `preferences` required array, 1–50 items | 422 |
| `kind` must be a `NotificationKind` value | 422 |
| a mandatory kind with `email: false` | 422 `"<kind> is mandatory; its email cannot be switched off."` |
| a kind with no mail channel | 422 |
| a kind the user cannot receive | 422 |

Body: the same list as GET, after the change. Only rows for the kinds sent are written.

## Unchanged

`POST /notifications/{id}/read` and `POST /notifications/read-all` are as in spec 035.
`read-all` marks only the visible notices of the filters given, or all of them with no
filters.
