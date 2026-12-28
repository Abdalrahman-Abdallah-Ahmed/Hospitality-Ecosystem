# Data Model: Super Admin Event Log

## `event_log` (extended)

| Column | Type | Rule |
| --- | --- | --- |
| `is_platform` | boolean, default `false` | Set only by `EventLogger`. When true, `hotel_id` is null |
| `hotel_group_id` | uuid, nullable, no foreign key | The account concerned when the event happened ([R2](research.md#r2-the-account-of-an-event)). Null on hotel rows and on events about no account |

Partial indexes, both `WHERE is_platform`:

- `event_log_platform_index` on `(occurred_at, id)`
- `event_log_platform_account_index` on `(hotel_group_id, occurred_at, id)`

The migration marks existing `platform.*` and `billing.*` rows. Their `hotel_group_id` stays null.

`EventLog::account()` belongs to `HotelGroup`, deleted accounts included. Rows stay append-only.

## Events in the log

| Group | Types | Actor |
| --- | --- | --- |
| Administration | `platform.account.*`, `platform.hotel.*`, `platform.user.*` | super admin |
| Impersonation | `platform.impersonation.started`, `.ended` | super admin; the subject is the user |
| Billing | `billing.*` | super admin, account owner or system |
| Sign-ins (new here) | `user.signed_in`, `user.signed_out`, `user.sign_in_failed` | the super admin; none on a failure |

## Record types

| Slug | Model | New slug |
| --- | --- | --- |
| `hotel-account` | `HotelGroup` | no |
| `hotel` | `Hotel` | no |
| `user` | `User` | no |
| `plan` | `Plan` | yes |
| `plan-version` | `PlanVersion` | yes |
| `subscription` | `Subscription` | yes |
| `order` | `Order` | yes |
| `credit-rate-set` | `CreditRateSet` | yes |
| `topup-pack` | `TopupPack` | yes |
| `exchange-rate` | `ExchangeRate` | yes |

New slugs need names in `lang/{en,ar}/labels.php`. They are not offered in the hotel log. None has a record history.
