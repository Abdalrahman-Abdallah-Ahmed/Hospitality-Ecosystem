# Contract: Delete Requests Become a Worded Cancellation

## Tool argument

| Tool | New optional argument | Effect |
| --- | --- | --- |
| `CancelReservationTool` | `admin_asked_to_delete: boolean` — "true only when the admin asked to delete the reservation" | confirmation summary only |
| `UpdateBookingStatusTool` | same, applies only when the new status is `cancelled` | confirmation summary only |

`handle()` ignores the argument; the audit record, the change and the refusals are unchanged.
`DecideBookingCancellationTool` is not changed.

## Confirmation summary

When the flag is true, `confirmationSummary()` returns the sentence followed by today's summary:

| Locale | Sentence (`lang/{locale}/advisor.php` → `delete_not_possible`) |
| --- | --- |
| en | `Deleting is not possible. This cancels it instead:` |
| ar | `لا يمكن الحذف. سيتم الإلغاء بدلًا من ذلك:` |

Example (en): `1. Deleting is not possible. This cancels it instead: Cancel reservation R-1042 for Omar Hassan (12–15 Mar).`

When the flag is false or absent, the summary is exactly today's.

## Instruction (Advisor `never_do`, always-on)

Replaces "Never delete anything. If the admin asks to delete a reservation or booking, offer to
cancel it." with:

> Never delete anything. If the admin asks to delete a reservation or booking, call the cancel
> tool with admin_asked_to_delete set to true; the confirmation the system shows tells them
> deleting is not possible. Anything else they ask to delete: say it cannot be deleted.

## Tests

`AdvisorDeleteConfirmationTest`: flag true → sentence + summary (en, ar); flag false/absent →
today's summary; the record is unchanged until confirmed and cancelled after. Eval cases in
[eval-additions.md](eval-additions.md). Documented in `docs/ai-advisor-chat-api-documentation.md`.
