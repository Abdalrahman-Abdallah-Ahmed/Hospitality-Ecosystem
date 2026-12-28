# Contract: Localization API

All changes are additive. Codes, ids, dates and numbers in responses are the same in both languages.

## Request header

```
X-Locale: ar
```

- Values: `en`, `ar`. Missing or anything else means `en`. It is never an error.
- Accepted on every `/api` route, including sign-in, password reset and `/api/superadmin`.
- Affects `message`, `errors`, label fields and exported files. It never affects access or data.
- It is not saved. Saving the choice is a separate call.

The payment return route keeps its `lang` parameter.

## Refusal reasons

Clients must read `body.reason`, not the message.

| Status | `body.reason` | When |
| --- | --- | --- |
| 403 | `super_admin_token` | A super admin's own token on a hotel route |
| 403 | `unauthorized` | A policy refused the action |
| 422 | `account_has_owner` | A second owner for an account |
| 422 | `staff_have_account_role` | Moving a hotel whose staff are attached to its account (Stage 5) |

The shape of the rest of each response does not change. The status shown for `account_has_owner` is the
one returned today.

## Saving the language

| Who | Route | Body |
| --- | --- | --- |
| Hotel user (exists) | `PATCH /api/settings/me` | `{ "language": "ar" }`; `null` returns to the hotel's default |
| Super admin (new) | `PATCH /api/superadmin/settings/me` | `{ "language": "ar" }`; `null` returns to English |

The new route answers `200` with:

```json
{ "message": "...", "code": 200, "body": { "locale": "ar", "locale_choice": "ar" } }
```

It answers `422` for any other value, and `403` to anyone who is not a super admin. `GET /api/user`
keeps returning `locale` and `locale_choice`.

## Language of a new account or hotel

An optional `language` (`en` or `ar`, else `422`), saved as the `general.language` setting:

| Route | Field | When missing |
| --- | --- | --- |
| Create an account (`POST /api/superadmin/accounts`) | `language` | English |
| Create a hotel (`POST /api/superadmin/accounts/{account}/hotels`) | `language` | The account's language |
| `POST /api/register` | `hotel.language` | English |

It decides the names of the teams and categories created with the hotel. Afterwards it is changed in the
general settings, which does not rename them.

## Labels

**`GET /api/permissions`**: `label` of each group and permission is in the request's language. `group`,
`value` and `action` do not change.

**`GET /api/event-log`** and **`GET /api/history/{type}/{id}`**: each entry gains `labels`.

```json
{
  "event_type": "status_changed",
  "changes": { "status": { "from": "pending", "to": "confirmed" } },
  "labels": {
    "event": "تغيرت الحالة",
    "reason": null,
    "fields": { "status": "الحالة" },
    "values": { "status": { "pending": "قيد الانتظار", "confirmed": "مؤكد" } }
  }
}
```

- `fields` covers every name in `changes`, `changed_fields` and `hidden_fields`.
- `GET /api/event-log/filters` returns the same names beside each event and field it lists.
- `values` covers only values the system defines. Text typed by people is not in it.
- An unknown name falls back to readable English, never a blank.

## Files

- List exports follow `X-Locale`: headings, statuses and yes/no values. Excel sheets are right to left
  in Arabic. File names and SQL exports do not change.
- Reservation and sales imports recognise Arabic and English headings and statuses in the same file.
- Import problems are written in the language of the user who uploaded the file.

## Links in emails

Invitation and password reset links gain `&lang=en|ar`, the recipient's language.
