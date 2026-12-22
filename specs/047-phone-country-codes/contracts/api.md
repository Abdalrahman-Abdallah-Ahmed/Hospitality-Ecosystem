# Contract: API changes

No new endpoints. Written and returned phone values change as below.

## Fields

| Endpoint | Field |
| --- | --- |
| `POST /api/guest`, `PUT /api/guest/{id}` | `phone_number` |
| Create and update reservation | `guests.N.phone_number` |
| Create and update user, hotel and super admin routes | `phone_number` |
| Update hotel; super admin create hotel | `phone`, `whatsapp_number` |
| Sign-up | `hotel.phone`, `hotel.whatsapp_number` |

**Accepted** (hotel in Egypt): `01121212122`, `201121212122`, `+20 112 121 2122`,
`0020 112 121 2122`, `٠١١٢١٢١٢١٢٢`. All are saved and returned as `+201121212122`.

A number of another country must start with `+` or `00`.

## Errors

`422` on the field above, in the existing validation error format.

| Case | English message |
| --- | --- |
| Not valid | This phone number is not valid. If it is from another country, start it with + and the country code. |
| No country set | Start this phone number with + and the country code, because the hotel has no country set. |
| Another user has it | The phone number has already been taken. |

The first two come from `lang/{en,ar}/phone.php`, in the signed-in user's language, or the browser's
language at sign-up. The third is the built-in error and stays in English.

## Lists

`?search=` on guests, users and stays finds a phone typed locally or in full. Partial search is
unchanged. `filter[phone_number]` matches only the saved form.

## `GET /api/check-paired`

`phone_number` may be a local number of the current hotel's country. The 7 to 15 digit rule stays.
`POST /api/pair` is unchanged and needs the full number.

## Import warnings

The codes `phone_country_unknown` and `phone_unrecognized` stay. Their meaning changes from "kept as
written" to "imported without the phone number". `no_phone` is not added for the same guest.

## Breaking changes for the frontend

- Numbers that were accepted can now return `422`.
- The returned number can differ from the one sent. Show the returned one.
- A picker that filters guests in the browser by the typed text will not match a local number
  against `+20…`. It should ignore the leading 0 or search on the server.
