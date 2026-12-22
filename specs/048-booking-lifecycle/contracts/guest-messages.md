# Contract: Guest Messages

Fixed text in `lang/en/booking_updates.php` and `lang/ar/booking_updates.php`. English unless the
guest's preferred language is Arabic. The WhatsApp text and the email body are the same; the email
adds a subject and uses the hotel's name as sender.

Every message names the hotel, the activity, its date and time when it has them, and the
reference. None contains the internal reason or a staff name.

| Kind | Says | Note |
|---|---|---|
| `confirmed` | Your booking is confirmed | |
| `declined` | We could not confirm your booking | `guest_note` |
| `moved` | Your booking has changed, with the new activity, date and time. Adds that it still waits for confirmation when it does | |
| `cancelled` | Your booking has been cancelled | `guest_note` |
| `cancelled_on_request` | Your booking has been cancelled as you asked | `guest_note` |
| `reservation_ended` | These activity bookings have been cancelled, one line each. One booking uses the same text | |
| `cancellation_declined` | Your booking is still in place | staff's `note` |

## Channel rules

| Switch | Channel used when |
|---|---|
| WhatsApp on | the guest has a phone number and wrote within WhatsApp's window |
| Email on | the guest has an email address |

Both apply independently, and neither replaces the other. The switches, contacts and window are
read when the message is sent.
