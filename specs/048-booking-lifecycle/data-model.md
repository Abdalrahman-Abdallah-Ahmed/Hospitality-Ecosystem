# Data Model: Booking Lifecycle

One additive migration, `2026_12_23_000001_add_booking_lifecycle.php`. No backfill: there is no
production data.

## `bookings` (changed)

| Column | Type | Meaning |
|---|---|---|
| `approval_requested_at` | timestamptz, null | Set when a concierge booking is saved waiting for staff. Never cleared |
| `auto_confirmed_at` | timestamptz, null | Set when the hotel's setting confirmed a concierge booking at once |
| `approval_reminder_at` | timestamptz, null | When the one reminder is due. Null when none is owed or it was sent |

- Waiting = `status = pending` and `approval_requested_at` is not null.
- Partial index on `(hotel_id, approval_reminder_at)` where `approval_reminder_at` is not null.
- Not fillable: only `BookingService` writes them. `approval_requested_at` is audited.
- `approval_reminder_at` is cleared when the booking leaves `pending`.

## `booking_updates` (new)

What one guest was told about one change to one booking. Uses `BelongsToHotel` and `HasUuids`. No
soft delete: rows are a delivery record, removed with their booking.

| Column | Type | Notes |
|---|---|---|
| `id` | uuid | time-ordered |
| `hotel_id` | uuid, FK | tenant |
| `booking_id` | uuid, FK, cascade | |
| `guest_id` | uuid, FK, cascade | who is told |
| `batch_id` | uuid, index | rows sent as one message |
| `kind` | string, check | `BookingUpdateKind` |
| `status` | string, check | `BookingUpdateStatus` |
| `whatsapp` | string, null, check | `BookingUpdateOutcome` |
| `email` | string, null, check | `BookingUpdateOutcome` |
| `guest_note` | text, null | staff's words for the guest |
| `previous_schedule` | jsonb, null | `moved` only: activity id, name, date, time the guest last knew |
| `claimed_at` | timestamptz, null | when a worker took it |
| `settled_at` | timestamptz, null | when the result was known |
| `created_at`, `updated_at` | timestamptz | |

Index `(booking_id, id)`.

### Enums

- `BookingUpdateKind`: `confirmed`, `declined`, `moved`, `cancelled`, `cancelled_on_request`,
  `reservation_ended`, `cancellation_declined`
- `BookingUpdateStatus`: `pending`, `sending`, `told`, `not_told`, `superseded`
- `BookingUpdateOutcome`: `sending`, `sent`, `failed`, `off`, `window_closed`, `no_address`

### States

```text
pending ──claim──▶ sending ──any channel sent──▶ told
   │                  └────────none sent───────▶ not_told
   ├──newer change before the claim──▶ superseded
   └──job failed for good, hotel suspended, or unsettled for 15 minutes──▶ not_told
```

A `sending` row whose claim is older than 5 minutes can be taken over. Channels already settled are
kept; one left at `sending` becomes `failed`.

### Reason shown with "Guest not told"

Derived from the two outcomes, first match wins:

| Condition | Reason |
|---|---|
| any `failed` | `send_failed` |
| both `off` | `channels_off` |
| WhatsApp `window_closed` | `window_closed` |
| otherwise | `no_contact` |

## `guests` (changed)

| Column | Type | Meaning |
|---|---|---|
| `email_from_chat` | boolean, default false | The address was typed by the guest in chat and does not identify them |

- Set only by `SaveGuestEmailTool`. Any other change of `email` sets it back to false. Saving the
  same address again is not a change, so the flag stays (accepted limit, research R11).
- `computeIdentityHash()` ignores the email while it is true, so the hash falls back to the phone.

## Hotel settings: section `bookings`

Hotel level only, stored in `hotels.settings`, declared in `SettingsCatalog`.

| Field | Values | Default |
|---|---|---|
| `confirmation_mode` | `instant`, `staff_approval` (`BookingConfirmationMode`) | `instant` |
| `guest_whatsapp_updates` | boolean | `true` |
| `guest_email_updates` | boolean | `true` |

## Permissions

`booking_settings.view`, `booking_settings.update`. Neither is an employee default.

## Notice kinds

| Kind | Recipients | Channels | Email default | Receipt subject |
|---|---|---|---|---|
| `booking.approval_needed` | `bookings.update_status` | app, email | on | `booking:{id}`; reminder `booking:{id}:reminder` |
| `booking.concierge_confirmed` | `bookings.update_status` | app, email | off | `booking:{id}` |

## Lock order

Unchanged from spec 046, with one step added at the end: reservation → activity → booking →
cancellation request → booking update.

## Audit events

| Event | Subject | When |
|---|---|---|
| `booking.auto_confirmed` | booking | saved confirmed by the hotel's setting |
| `booking.guest_notified` | booking | a guest update settled, with kind, result and channels |
| `guest.updated` | guest | address saved from chat, by the Concierge |
| `settings_updated` | hotel | a setting changed (existing) |
