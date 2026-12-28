# Contract: Super Admin Event Log API

Both endpoints need the API key and a super admin's own token. Any other user, and any impersonation session, gets
`403` before the filters are checked. A missing API key or login token gets `401`. Bodies use the standard `{ message, code, body }`.

## `GET /api/superadmin/event-log`

Platform events, newest first.

| Parameter | Value |
| --- | --- |
| `account_id` | uuid |
| `actor_id` | uuid of the person who acted |
| `actor_kind` | one or several, comma-separated |
| `event_type` | one or several, comma-separated, at most 50 |
| `subject_type` | a slug from `/filters`; required with `subject_id` |
| `subject_id` | uuid |
| `result` | `succeeded`, `failed` or `refused` |
| `from`, `to` | `Y-m-d`, UTC days, both included; `to` on or after `from` |
| `per_page` | 1 to 100, default 25 |
| `page` | from 1 |

Filters combine. A valid value with no entries gives an empty list. A malformed or unknown one gives `422` naming the parameter.

`body` is the usual paginated list. One entry:

```json
{
  "id": "uuid",
  "occurred_at": "2026-12-28T09:14:03+00:00",
  "event_type": "platform.account.suspended",
  "result": "succeeded",
  "reason": null,
  "actor_kind": "user",
  "actor": { "type": "user", "id": "uuid", "name": "Mona" },
  "impersonated_user_id": null,
  "account": { "id": "uuid", "name": "Acme Hotels" },
  "subject": { "type": "hotel-account", "id": "uuid", "name": "Acme Hotels" },
  "changes": null,
  "labels": { "event": "Platform Account Suspended", "reason": null, "fields": {}, "values": {} },
  "context": { "ip": "203.0.113.7", "route": "api/superadmin/accounts/uuid/suspend", "reason": "Unpaid" }
}
```

- `account` is null when the event concerns none, or was recorded before this feature.
- `actor` is null for the system and for a failed sign-in.
- `subject.name` can be null on entries recorded before this feature.
- A reason typed by a super admin is in `context.reason`, where it is stored today. The top-level `reason` holds a code, such as `password` or `two_factor` on a failed sign-in.
- `context` has no fixed keys beyond `ip`, `route` and `queue`. It never holds a token or password.

## `GET /api/superadmin/event-log/filters`

```json
{
  "actors": [{ "id": "uuid", "name": "Mona" }],
  "actor_kinds": ["user", "system"],
  "event_types": ["billing.order_paid", "platform.account.suspended"],
  "subject_types": ["hotel-account", "hotel", "user", "plan"],
  "results": ["succeeded", "failed", "refused"],
  "labels": {
    "event_types": { "platform.account.suspended": "Platform Account Suspended" },
    "subject_types": { "hotel-account": "Hotel Account" }
  }
}
```

`actors` and `event_types` are those present in the log. Accounts are not listed: pick one from
`GET /api/superadmin/accounts`.
