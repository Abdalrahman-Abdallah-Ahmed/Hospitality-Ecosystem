# Super Admin Accounts API Documentation

> **Language (spec 053):** `message` and `errors` follow the `X-Locale` header; codes and data never change. See [localization.md](localization.md).

For the frontend's super admin area: how a super admin onboards a customer and administers accounts, hotels and users without SQL.

All endpoints below sit under `/api/superadmin`, in `routes/superadmin.php`, and only a super admin can call them.

## Required Headers

```http
X-API-KEY: {your_api_key}
Authorization: Bearer {super_admin_login_token}
Accept: application/json
Content-Type: application/json
```

## Response Format

Responses use the usual wrapper:

```json
{
  "message": "Account created successfully.",
  "code": 201,
  "body": {}
}
```

Field validation failures return Laravel's `{ "message", "errors" }` shape with `422`. Other refusals use the wrapper with `body: null`.

| Status | Meaning |
| --- | --- |
| `401` | No valid API key or login token |
| `403` | The caller isn't a super admin, or the request was refused for a reason given below |
| `404` | Unknown or soft-deleted id in the path, or a super admin as the target user |
| `422` | Invalid fields, or a rule below refused the change |

List endpoints take the usual `search`, `sort` (`-field` for descending), `page`, `per_page` and `filter[column]=value`.

## Onboarding a Customer

*Since 2026-12-01 (spec 034):* every new account starts a 14-day trial holding one hotel. Adding a second hotel to a trial account answers `422` with `body.reason = "trial_hotel_limit"` until you raise the limit or the account pays for a plan. See [Super Admin Billing](superadmin-billing-api-documentation.md).

1. `POST /accounts` creates the account.
2. `POST /accounts/{account}/hotels` creates each hotel.
3. `POST /users` with `hotel_id` and `role=admin` creates the first admin. Send `group_role=owner` to make them the account's owner, who reaches every hotel in it. Without it they reach only their hotel: nobody is made an owner automatically.
4. The admin receives an email, sets a password through [`POST /api/reset-password`](auth-api-documentation.md#4-set-a-new-password), and logs in.

The super admin never knows the password. Every write is recorded in the audit trail with the super admin as actor, where no hotel user can read it.

## Accounts

An account is the paying customer (a hotel group). Contract fields are neither returned nor accepted, and can't be filtered, sorted or searched on.

```json
{
  "id": "019f9b37-c260-7abc-9000-1234567890ab",
  "name": "Acme Hotels",
  "slug": "acme",
  "country_code": "EG",
  "default_currency": "EGP",
  "default_timezone": "Africa/Cairo",
  "hotels_count": 2,
  "users_count": 14,
  "suspended_at": null,
  "suspended_by": null,
  "suspended_reason": null,
  "created_at": "2026-11-06T10:00:00.000000Z",
  "updated_at": "2026-11-06T10:00:00.000000Z"
}
```

`hotels_count` counts live hotels. `users_count` counts each non-super-admin user once, whether attached by account, a live home hotel or a live membership.

| Method and path | Purpose | Notes |
| --- | --- | --- |
| `GET /accounts` | List | Filter and sort on the fields above except the counts and the suspension fields. `search` reads `name` and `slug`. `filter[suspended]` is described in [Suspending a customer](#suspending-a-customer). `filter[subscription_state]` and `filter[plan_id]`, and each account's `subscription` summary, are in [Super Admin Billing](superadmin-billing-api-documentation.md#account-list) |
| `POST /accounts` | Create | `201` |
| `GET /accounts/{account}` | View | |
| `PUT /accounts/{account}` | Edit | Partial |
| `DELETE /accounts/{account}` | Soft-delete | `422` while it has a live hotel |

| Field | Create | Rules |
| --- | --- | --- |
| `name` | required | string, max 255 |
| `slug` | required | string, max 255. Unique, including soft-deleted accounts |
| `country_code` | optional | 2 characters |
| `default_currency` | optional | 3 characters. Defaults to `EUR` |
| `default_timezone` | optional | Valid timezone. Defaults to `UTC` |

## Hotels

Responses use the same hotel object as [the hotel API](hotel-api-documentation.md), plus `suspended_at`, `suspended_by`, `suspended_reason` and `is_suspended`. Hotel staff never see those four. Everything else about a hotel stays with its own admin.

| Method and path | Purpose | Notes |
| --- | --- | --- |
| `GET /hotels` | List across accounts | `filter[hotel_group_id]={account}`, `filter[suspended]` |
| `POST /accounts/{account}/hotels` | Create or restore | `201` |
| `GET /hotels/{hotel}` | View | |
| `PUT /hotels/{hotel}` | Edit or move | `name`, `slug`, `hotel_group_id` only |
| `DELETE /hotels/{hotel}` | Soft-delete | Its staff can no longer reach it. Links and tokens stay |
| `GET /hotels/{hotel}/staff-roles` | The hotel's staff roles | Read-only. See [A hotel's staff roles and teams](#a-hotels-staff-roles-and-teams) |
| `GET /hotels/{hotel}/teams` | The hotel's teams | Read-only. Same |

### A hotel's staff roles and teams

*Added 2026-11-10 (spec 028).* `GET /hotels/{hotel}/staff-roles` and `GET /hotels/{hotel}/teams` list one hotel's roles and teams, to offer them when [changing a user's access](#changing-access). They replace the hotel routes `GET /api/staff-roles?filter[hotel_id]=` and `GET /api/team?filter[hotel_id]=`, which refuse a super admin's own token.

- Only the named hotel's records, never another hotel's. A deleted staff role isn't listed.
- The usual `filter[<column>]`, `search`, `sort` (`-name` for descending), `page` and `per_page` (1–100, default 15).
- Each item has the same shape as on the hotel routes: a [staff role](staff-roles-api-documentation.md) with `permissions` and `users_count`, or a [team](task-management-api-documentation.md).
- `404` for an unknown or deleted hotel. A suspended hotel is listed as usual.
- Read-only: only a hotel's own admins define roles and teams.

### Create fields

`name` and `slug` are required. `timezone`, `currency`, `country_code`, `city`, `address`, `email`, `phone` and `whatsapp_number` are optional and saved with their country code (`422` when they cannot be, see [Phone numbers](guest-api-documentation.md#phone-numbers)). A new hotel without a timezone or currency takes the account's defaults.

`language` (`en` or `ar`) is optional for a new account and a new hotel (spec 053). A hotel without one uses its account's, else English. It is changed later in the general settings.

A new hotel gets its default teams and categories. It has no owner of its own: the account's owner, if it has one, reaches it at once.

### Slugs and restoring

| Slug is held by | Result |
| --- | --- |
| A live hotel | `422` |
| A soft-deleted hotel in this account | That hotel is restored with its data, and the fields you sent. The same `id` comes back with `201` |
| A soft-deleted hotel in another account | `422` "The slug has already been taken." The deleted hotel isn't touched |

Editing a hotel's slug to one any hotel holds, including a soft-deleted one, returns `422`.

### Moving a hotel to another account

Users attached only through their home hotel follow it. A move returns `422` while any of these is true, because someone would end up linked across accounts:

- the hotel has memberships;
- a user based at the hotel is attached directly to its account, such as a customer who registered themselves and owns their account. `PUT /users/{user}/access` with `group_role: null` detaches them. This refusal carries `body.reason: staff_have_account_role`; read it, not the text;
- a user based at the hotel has memberships in other hotels.

The account's owner stops reaching a hotel that moves out, and the destination's owner reaches it at once. Nobody becomes the destination's owner by moving: assign one afterwards if needed.

The destination must be a live account.

## Users

Every user who isn't a super admin. Super admins never appear in a list, and return `404` as a target.

Responses use the same user object as [the user API](user-management-api-documentation.md), plus `hotel_ids`, the user's memberships.

| Method and path | Purpose | Notes |
| --- | --- | --- |
| `GET /users` | List | `filter[hotel_group_id]`, `filter[hotel_id]`, `filter[role]`. Account and hotel filters find users attached in any way |
| `POST /users` | Create | `201` |
| `GET /users/{user}` | View | |
| `PUT /users/{user}` | Edit details | `name`, `email`, `phone_number` |
| `PUT /users/{user}/access` | Change access | See below |
| `POST /users/{user}/password-reset` | Send a reset email | See below |
| `POST /users/{user}/revoke-tokens` | Cut off access | See below |
| `DELETE /users/{user}` | Delete for good | See below |

### Creating a user

| Field | Rules |
| --- | --- |
| `name` | required |
| `email` | required, unique |
| `phone_number` | optional, unique by digits. Completed with the target hotel's country, `422` when it cannot be; a user with no hotel needs the full number (see [Phone numbers](guest-api-documentation.md#phone-numbers)) |
| `role` | required, `admin` or `employee` |
| `hotel_id` | required, a live hotel. It can't be changed later |
| `hotel_group_id` | optional. The hotel must belong to this account |
| `group_role` | optional, `owner`, for admins only. Also attaches the user to the hotel's account. `422` with `This account already has an owner.` if it has one |

The user gets a random password nobody knows, and an email with a link that lasts 72 hours. A `password` in the request is ignored.

The response includes `reset_email_sent`. When it is `false`, the email failed but the user exists: don't create them again, use `POST /users/{user}/password-reset`.

### The super admin role

`role=super_admin` returns `403` "The super admin role cannot be assigned through the API." on every endpoint, for every caller. A request that is also invalid in another way may get `422` first. Nothing is written either way.

### Changing access

`PUT /users/{user}/access` takes any of the following, and is all or nothing.

| Field | Rules |
| --- | --- |
| `role` | `admin` or `employee` |
| `group_role` | `owner` or `null`. Admins only. `owner` attaches the user to their account, `422` if they have none, and `422` with `This account already has an owner.` if it has another. `null` ends the ownership and clears `hotel_group_id` |
| `hotel_ids` | Replaces the user's memberships. A hotel being added must be live and in the user's account, or `422` |
| `staff_role_id` | Employees only, or `422`. From the user's home hotel, or `403` |
| `team_id` | A team in the user's home hotel, or `403`. `null` clears it |

- The home hotel stays reachable whether or not it is in `hotel_ids`.
- A membership in a soft-deleted hotel isn't touched, so restoring the hotel returns access.
- Becoming an admin removes the staff role. It never makes the user an owner.
- Becoming an employee removes the account-wide role and clears `hotel_group_id`.
- An account has at most one owner, and may have none, which changes nothing for its hotels' admins. To replace an owner, send `group_role: null` for the current one, then `owner` for the new one.

### Password email

`POST /users/{user}/password-reset` sends a link that lasts 60 minutes, and cancels any link still pending once it is sent.

| Status | Meaning |
| --- | --- |
| `200` | Sent |
| `429` | A link went out under a minute ago |
| `503` | The email failed. Nothing is recorded, and any link the user already holds still works |

### Revoking access

`POST /users/{user}/revoke-tokens` removes all the user's login tokens and pairing codes and unpairs their WhatsApp device, so the Admin Advisor stops answering them. It succeeds even with nothing to revoke. To lock out a compromised user, call this, then send a reset email.

### Deleting a user

*Added 2026-11-10 (spec 028).* `DELETE /users/{user}` deletes the user for good. It replaces `DELETE /api/users/{id}`, which refuses a super admin's own token.

| Status | Meaning |
| --- | --- |
| `200` | `User deleted successfully.` The row is gone, all the user's tokens are revoked (an impersonation session for them ends), and the account's seat count drops |
| `404` | Unknown user, or a super admin |
| `409` | `Transfer ownership first: clear this user's owner role, then delete them.` The user is an account owner. Nothing changes |

To delete an owner, first send `PUT /users/{user}/access` with `{ "group_role": null }`, optionally make another user owner the same way, then delete. An account is never left without an owner by a delete.

## Suspending a Customer

A full stop for an account or one hotel, for a customer who hasn't paid. Data is kept, and reactivating restores everything. `is_active` isn't involved.

| Method and path | Body | Result |
| --- | --- | --- |
| `POST /accounts/{account}/suspend` | `reason` (required, max 1000) | `200` with the account. `422` with no reason, or if already suspended |
| `POST /accounts/{account}/reactivate` | none | `200` with the account. `422` if not suspended |
| `POST /hotels/{hotel}/suspend` | `reason` (required, max 1000) | `200` with the hotel. `422` with no reason, or if already suspended in its own right |
| `POST /hotels/{hotel}/reactivate` | none | `200` with the hotel. `422` if not suspended in its own right |

A hotel counts as suspended when it or its account is. Each keeps its own fields, and changing one never changes the other:

- A hotel can be suspended inside a suspended account, and stays suspended after the account returns.
- Reactivating a hotel inside a suspended account clears the hotel's fields, and it still counts as suspended.
- `suspended_at`, `suspended_by` and `suspended_reason` describe the record's own suspension. On a hotel, `is_suspended` is true through either.

While suspended:

- **Login and the API**: staff get a `403` with `body.reason = "suspended"`. See [the auth API](auth-api-documentation.md#suspended-account-or-hotel). A user with another active hotel keeps working there.
- **Background jobs**: a hotel's jobs don't run, and leave no `failed_jobs` row. A job with a cleanup handler still runs it, so an import or voucher email in progress ends failed. Skipped work isn't replayed. Staff redo imports and vouchers after reactivation.
- **Proactive messages**: one still valid at reactivation may send late, if the normal checks allow it.
- **Knowledge rebuilds**: a suspended hotel's items count as failed, and the rebuild still finishes. Run another after reactivation to bring that hotel's passages up to date.
- **WhatsApp**: see [the WhatsApp API](whatsapp-device-api-documentation.md#suspended-hotels).

Not stopped: notifications queued before the suspension, and a pairing code issued before it (it pairs a device that only gets the fixed reply). A suspended customer can still register a new, empty account.

**Billing suspension is separate** (spec 036). An account that leaves an order unpaid past its due date (and past its grace period, if one is configured; none by default) becomes `billing_suspended` on its subscription: read-only, with login still working, and lifted automatically by payment. It never sets or clears the fields above, and suspending or reactivating here never changes it. `GET /accounts` shows it under `subscription.billing_suspended_at` (and grace under `subscription.grace_ends_at`). See [superadmin-billing-api-documentation.md](superadmin-billing-api-documentation.md#payments-and-billing-standing-spec-036).

`filter[suspended]` takes `true`, `false`, `1` or `0` on `GET /accounts` and `GET /hotels`. For hotels, it includes hotels of a suspended account. Anything else returns `422`.

## Audit

Each successful write records one event in `event_log`, with no hotel attached, so it never appears on a hotel's event log:

| Event | When |
| --- | --- |
| `platform.account.created`, `.updated`, `.deleted` | Account writes |
| `platform.hotel.created`, `.updated`, `.deleted` | Hotel writes. A restore is `.created` with `context.restored = true` |
| `platform.user.created`, `.updated`, `.access_changed` | User writes. An email sent on create isn't recorded separately |
| `platform.user.password_reset_sent`, `.access_revoked` | Reset access |
| `platform.user.deleted` | A user deleted. `changes` holds the deleted user's `name`, `email`, `role`, `hotel_id` and `hotel_group_id` as `from` values, and `context.tokens_revoked` the number of tokens removed |
| `platform.account.suspended`, `.reactivated` | Account suspension. A suspension has `context.reason` |
| `platform.hotel.suspended`, `.reactivated` | Hotel suspension. A suspension has `context.reason` |

An edit that changes nothing records no event. A user completing a reset records none, because no super admin acted. Events never contain a password, hash or token.
