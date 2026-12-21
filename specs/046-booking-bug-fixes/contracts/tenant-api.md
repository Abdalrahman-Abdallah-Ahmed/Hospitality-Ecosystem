# Contract: Tenant API

All routes keep the existing tenant stack and response envelope. No permission is added.

## New: preview of affected bookings

`GET /api/reservation/{reservation}/activity-bookings/impact`

| Query | Rule |
|---|---|
| `action` | required: `cancel`, `no_show`, `check_out` or `delete` |
| `stay_ids[]` | optional, only with `no_show` or `check_out`: rooms of this reservation. The lists are empty when the action on those rooms together would not end the reservation |

Authorized as the action itself: `cancel` needs `reservations.update`, `no_show` needs
`reservations.no_show`, `check_out` needs `stays.check_out` and `delete` needs
`reservations.delete`. Another hotel's reservation is `404`. It changes nothing and is optional.

```json
{
  "message": "Affected activity bookings fetched successfully.",
  "code": 200,
  "body": {
    "cancelled": [
      {
        "id": "…", "reference": "DCB-4K2P", "item_name": "Snorkeling trip",
        "scheduled_date": "2027-01-12", "scheduled_time": "10:00",
        "pax": 3, "status": "confirmed", "charge_model": "folio"
      }
    ],
    "kept_prepaid": [],
    "needs_attention": []
  }
}
```

In the preview, `cancelled` holds what would be cancelled.

## Changed: reservation responses

The same three lists appear as `activity_bookings`:

| Endpoint | Where | Lists used |
|---|---|---|
| `PATCH /api/reservation/{id}` | `body.activity_bookings`, only when the status or dates changed | all |
| `POST /api/reservation/{id}/no-show`, `POST /api/stays/{id}/no-show` | `body.activity_bookings` | `cancelled`, `kept_prepaid` |
| `POST …/undo-no-show` (both) | `body.activity_bookings` | `needs_attention` |
| `POST /api/reservation/{id}/check-out`, `POST /api/stays/{id}/check-out` | `body.activity_bookings` | `cancelled`, `kept_prepaid` |
| `DELETE /api/reservation/{id}` | `body.activity_bookings` (the body was null) | `cancelled`, `kept_prepaid` |

`needs_attention` holds:

- after an undo or a reactivation: bookings that ending the reservation had cancelled, whose
  last day is today or later;
- after a date change: live bookings outside the new dates.

## Changed: activities

`price_basis` (`per_person` or `per_booking`) is accepted by `POST` and `PATCH /api/activity`,
optional with default `per_person`, and returned wherever an activity is. The activity export
gains a "Price Basis" column after "Price".

`GET /api/activity/{activity}/availability`: today is returned with `past: true` and reason
`past_time` once all its windows have ended.

## Changed: bookings

Responses add `unit_price`, `price_basis`, `value_entered` and `cancellation_cause`.

| Endpoint | Change |
|---|---|
| `POST /api/booking` | `expected_value` is only for a typed value; left out, it is calculated |
| `PATCH /api/booking/{id}` | accepts `expected_value` (number of at least 0, or null to return to the calculated value) |
| `POST /api/booking/{id}/status` | `realised_at` with no offset is hotel time (was UTC) |

New refusals, all `422`:

| When | Form |
|---|---|
| Start time has passed | `unavailable.reason: past_time`, `overridable: false` |
| Reservation or stay is not the guest's | message |
| Reservation is cancelled or a no-show | message |
| Attended or no-show before the booking's date | message |
| Attendance time in the future or before the booking's date | message |

## Changed: proactive messages

`reason` may be `booking_rescheduled`.
