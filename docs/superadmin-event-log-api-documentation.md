# Super Admin Event Log API Documentation

> **Language (spec 053):** `message`, `errors` and `labels` follow the `X-Locale` header; codes and data never change. See [localization.md](localization.md).

*Added 2026-12-28 (spec 054).* What happened on the platform itself, across all accounts, in one read-only list:
super admin actions and sign-ins, support (impersonation) sessions, and billing. A hotel's own events are not
here. They are in that hotel's [activity log](event-log-api-documentation.md), which a super admin reads by
[impersonating](superadmin-impersonation-api-documentation.md) one of its admins.

## Who Can Call This

Only a super admin, with their own token. Headers: `X-API-KEY`, `Authorization: Bearer <token>`,
`Accept: application/json`.

| Status | Meaning |
| --- | --- |
| `401` | No valid API key or login token |
| `403` | Any other user, or an impersonation session. This comes before the filters are checked |
| `422` | A filter that can't be read, named in `errors` |

## `GET /api/superadmin/event-log`

Newest first. `body` is a paginated collection (`data`, `links`, `meta`). Filters combine.

| Param | Rule |
| --- | --- |
| `account_id` | uuid. Events on the account, its hotels, users, subscription, orders and credits |
| `actor_id` | uuid of the person who acted |
| `actor_kind` | `user`, `system`; comma-separated |
| `event_type` | actions from `/filters`; comma-separated, at most 50 |
| `subject_type` | a record type from `/filters`; required with `subject_id` |
| `subject_id` | uuid |
| `result` | `succeeded`, `refused`, `failed` |
| `from`, `to` | `Y-m-d`, UTC days, both included |
| `per_page` | 1 to 100, default 25 |
| `page` | from 1 |

A valid value that no entry has gives an empty list.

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

- `actor` is `null` for the system and for a failed sign-in, where nobody proved who they are.
- `account` is `null` when the event concerns none, such as a plan or a super admin's sign-in.
- `account.name` is the account's name today; `actor.name` and `subject.name` are the names when it happened.
- `changes` is `{ field: { "from", "to" } }`, with the fields' names in `labels.fields`.
- `context.reason` is what a super admin typed. The top-level `reason` is a code: `password` or `two_factor` on a failed sign-in, named in `labels.reason`.
- `context` can hold other keys that depend on the action.

### What is in it

| What | `event_type` |
| --- | --- |
| Accounts, hotels, users | `platform.account.*`, `platform.hotel.*`, `platform.user.*` |
| Support sessions | `platform.impersonation.started`, `.ended`. The actor is the super admin, the subject the user |
| Billing, whoever caused it | `billing.*` |
| Super admin sign-ins | `user.signed_in`, `user.signed_out`, `user.sign_in_failed` |

Changes to shared knowledge and to a super admin's own preferences are not in it.

### Limits

- Entries recorded before 2026-12-28 have no `account`, so `account_id` does not find them. Some have no `subject.name`.
- When a hotel moves to another account, the move is listed under the new one. Earlier events stay with the old one. Filter by the hotel to see both.
- A support session that runs out of time has no `ended` entry. `context.expires_at` of its start says when it was due to end.
- Sign-ins with an unknown email, or stopped by the rate limit, are not recorded.

## `GET /api/superadmin/event-log/filters`

```json
{
  "actors": [{ "id": "uuid", "name": "Mona" }],
  "actor_kinds": ["user", "system"],
  "event_types": ["billing.order_paid", "platform.account.suspended"],
  "subject_types": ["hotel-account", "hotel", "user", "plan", "plan-version", "subscription", "order", "credit-rate-set", "topup-pack", "exchange-rate"],
  "results": ["succeeded", "refused", "failed"],
  "labels": {
    "event_types": { "platform.account.suspended": "Platform Account Suspended" },
    "subject_types": { "hotel-account": "Hotel Account" }
  }
}
```

`actors` and `event_types` are those the log holds, deleted people included. For `account_id`, pick from
[`GET /api/superadmin/accounts`](superadmin-accounts-api-documentation.md).
