# Data Model: Country Codes on All Phone Numbers

No table, column or index changes. What the existing columns may hold changes.

## Columns

| Column | Saved form | Country used |
| --- | --- | --- |
| `guests.phone_number` | `+` and digits, or null | The guest's hotel |
| `users.phone_number` | `+` and digits, or null; unique by digits | The user's home hotel; none for a user with no hotel |
| `hotels.phone` | `+` and digits, 3 to 6 digits, or null | The hotel itself |
| `hotels.whatsapp_number` | `+` and digits, or null | The hotel itself |
| `whatsapp_devices.phone_number` | Digits only, unchanged | Not used: WhatsApp sends full numbers |
| `whatsapp_inbound_messages.phone_number` | Digits only, unchanged | Not used |

A hotel's country is `hotels.country_code`, else `hotel_groups.country_code`.

`guests.identity_hash` is computed from the full number, as it is from any changed number today.

## Reading a typed number

| Input | Result |
| --- | --- |
| Blank | Null |
| Starts with `+` or `00`, valid | Full number |
| Other, valid in the hotel's country (with or without its country code) | Full number |
| Other, and no usable country | `country_unknown` |
| Anything else, including text with no digits | `unrecognized` |

## `PhoneProblem` (new enum)

| Case | Value | Used as |
| --- | --- | --- |
| `COUNTRY_UNKNOWN` | `phone_country_unknown` | Error text; import warning code (unchanged value) |
| `UNRECOGNIZED` | `phone_unrecognized` | Error text; import warning code (unchanged value) |

## Old records

A row that holds an incomplete number is completed the next time it is saved, if it can be. If it
cannot be, or if another user already has that number, it stays as it is and the save succeeds.
