# Contract: Tenant API

No new route. Same tenant stack, envelope and permissions, except where stated.

## Settings: new section `bookings`

`GET /api/settings/hotel/bookings` needs `booking_settings.view`.
`PATCH /api/settings/hotel/bookings` needs `booking_settings.update`.
There is no account-level section.

```json
{ "values": { "confirmation_mode": "staff_approval", "guest_whatsapp_updates": true, "guest_email_updates": false } }
```

Any subset may be sent. An unknown mode or a non-boolean switch is `422`.

## Changed: every booking body

| Field | Meaning |
|---|---|
| `awaiting_approval` | `true` while a concierge booking waits for staff |
| `approval_requested_at` | when it started to wait, else `null` |
| `guest_update` | what the guest was last told, or `null` when nothing was ever due. Present on the booking list, a single booking, and booking writes |

```json
"guest_update": {
  "kind": "moved",
  "status": "told",
  "channels": { "whatsapp": "window_closed", "email": "sent" },
  "reason": null,
  "at": "2026-12-23T09:15:00Z"
}
```

- `status`: `sending`, `told` or `not_told`. A row not yet picked up is also shown as `sending`.
- `reason`: only with `not_told`: `send_failed`, `channels_off`, `window_closed` or `no_contact`.
- `kind`: `confirmed`, `declined`, `moved`, `cancelled`, `cancelled_on_request`,
  `reservation_ended` or `cancellation_declined`.
- It is `null` for a booking confirmed instantly in chat: the concierge's reply told the guest. If
  that reply was lost, it is a `confirmed` update like any other.

Right after a change the status is normally `sending`. Read the booking again for the result.

## Changed: booking list

`GET /api/booking?awaiting_approval=1` lists only waiting bookings; `0` leaves them out. It is also
accepted by the export.

## Changed: cancelling

| Endpoint | New optional field |
|---|---|
| `POST /api/booking/{id}/status` with `cancelled` | `guest_note`, text up to 1000 |
| `POST /api/booking/{id}/cancellation-request/approve` | `guest_note`, text up to 1000 |

- `guest_note` is sent to the guest. `reason` never is.
- `guest_note` with any status other than `cancelled` is `422`.
- Declining a cancellation request is unchanged: its `note` is what the guest reads.

## Changed: activity update and delete

`PATCH /api/activity/{id}` adds `affected_bookings` to the activity when the edit touched its
status, season, closures, hours, or lowered its capacity. Otherwise the field is absent.
`DELETE /api/activity/{id}` returns `{ "affected_bookings": … }`; its body was `null`.

```json
"affected_bookings": {
  "count": 3,
  "closed": [
    { "id": "…", "reference": "DCB-4K2P", "item_name": "Snorkeling trip",
      "scheduled_date": "2027-01-12", "scheduled_time": "10:00", "pax": 3,
      "status": "confirmed", "charge_model": "folio",
      "guest": { "id": "…", "first_name": "Mona", "last_name": "Adel" } }
  ],
  "over_capacity": [
    { "date": "2027-01-14", "capacity": 5, "booked": 8, "over_by": 3, "bookings": [] }
  ]
}
```

- `count` is the number of different bookings.
- Without `bookings.view` the body is `{ "count": 3 }` only.
- The change is always saved. No booking is changed and no guest is told.

## Changed: guests

`email_from_chat` (read-only boolean) is returned with a guest. Staff setting another address
clears it; sending the same address back does not.

## Changed: cancellation request tasks

`guest_notice_status`, `guest_notice_channel`, `guest_notice_reason` and `guest_notice_at` stay
`null` on tasks that ask to cancel a booking. Read the booking's `guest_update` instead.

## Notifications

Two new kinds appear in the notification list, the preferences and the notification settings:
`booking.approval_needed` and `booking.concierge_confirmed`. Both link to
`{ "resource": "bookings", "id": "…" }`. A reminder has `"reminder": true`.

## Frontend work

- A Bookings section in hotel settings.
- A waiting filter and badge on the booking list, and "Guest not told" with its reason.
- A separate, clearly labelled note for the guest when declining or cancelling.
- The affected bookings after an activity is changed or deleted.
- `src/components/tasks/`: show the booking's `guest_update` on cancellation requests.
- `RecommendationsSection`: no "Book" button when the reservation is cancelled or no-show. The
  reservation's status is already available; the backend does not change.
