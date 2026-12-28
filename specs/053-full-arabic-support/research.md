# Research: Full Arabic Support

Findings come from reading both repositories on 2026-12-26.

## R1. How a request's language is chosen

**Decision**: The dashboard sends `X-Locale: en|ar` on every call, signed in or not. A global
middleware sets the application language from it. With no header or another value, it is English. The
language is set at the start of every request and not reset at the end.

**Rationale**:
- The screen's language is the right one for messages, and only the dashboard knows it. It covers
  sign-in and support sessions (FR-008) with no extra rule.
- Until the dashboard sends the header, nothing changes. A user who already chose Arabic notices would
  otherwise get Arabic messages inside an English dashboard.
- Global, so refusals before authentication and unknown routes are covered too.
- CSV files are written after the middleware has finished, so a reset at the end would turn their
  headings back to English.
- CORS already allows any request header.

**Alternatives considered**: `Accept-Language` (browsers send it on their own, so it does not show what
the user chose); the saved user language (unknown before sign-in, and wrong in a support session).

`PhoneProblem` already picks a language from the user or browser. It uses `X-Locale` when present and
otherwise keeps its current rule. The payment return page keeps its own rule, because the payment
provider opens it.

## R2. Where the texts live

**Decision**: Sentences written in code become `__('The sentence.')`, with Arabic in `lang/ar.json`.
Sentences with values use placeholders. Existing keyed files stay. New keyed files are only for sets of
names (`labels`, `setup`, `system_tasks`) and for the framework's own files.

**Rationale**: English stays readable where it is used, existing tests that check English keep passing,
and a missing Arabic text falls back to English by itself (FR-026). About 300 invented key names are
avoided.

**Alternatives considered**: Translating inside `apiResponse()` (hides missing texts, cannot handle
sentences with values, and would pass text containing user input to the translator); a key for every
sentence (much larger change for no gain).

## R3. Messages the dashboard compares

**Finding**: The dashboard compares three English messages: `Super admins use /api/superadmin.`,
`This account already has an owner.` and `This action is unauthorized.`

**Decision**: Add `body.reason` to these refusals: `super_admin_token`, `account_has_owner` and
`unauthorized`, as suspension and subscription refusals already do. The dashboard reads the reason.

**Found later (2026-12-26, by the frontend session, confirmed in both repositories)**: five more places
read part of an English text. None is translated in Stage 1, so nothing breaks yet. Each needs a code
before its sentence is translated, and the dashboard must read the code before that stage is released.

| Backend | Text the dashboard looks for | Also reads | Stage |
| --- | --- | --- | --- |
| `RoomAssignmentRules::clashMessage()` | "is booked for … on overlapping nights" | Reservation code | 2 |
| `RoomAssignmentService`, `ReservationCreator` | "Room … is checked in; move the guest" | Room number | 2 |
| `RoomHoldConflict::MESSAGE` | "was just taken by another reservation" | | 2 |
| `ReservationRoomSync` (over capacity) | "The party (" | | 2 |
| `HotelAdministration` (moving a hotel) | "account-wide role" | | 5 |

**Built in Stage 2**: the four room refusals carry `reasons.{field}` in their `422`: `room_booked`,
`room_checked_in`, `room_just_taken` and `party_too_large`, each with its facts (`App\Enums\RoomRefusal`).
A sixth place was found: `TaskModal.tsx` recognises a guest's memory request by its title, "Memory request
— …". Tasks now have `memory_request`. The released dashboard reads the codes, so since 2026-12-27 all five texts are translated too.

## R4. Validation messages and field names

**Decision**: Publish the framework's `validation`, `auth`, `passwords` and `pagination` files in both
languages. Field names go in the `attributes` list of `validation.php`, using the label on the form. A
request class adds `attributes()` only when one field has different labels on different forms.
Hand-written messages follow R2 and use `:attribute`.

**Rationale**: One list keeps names the same everywhere and satisfies FR-015.

## R5. Names of statuses, permissions and events

**Decision**: Each side translates what it writes. The dashboard keeps its own label maps (142 today)
and translates them. The backend translates only names it sends or writes to files: permission and
settings labels, usage features, event names, export values. API codes do not change.

The activity log gains `labels` with the event's name, the field names, and the names of enum values,
worked out when it is read. Stored rows are untouched, so old events are covered (FR-017). A `reason`
that is a known code gets a label; a reason typed by a person is shown as typed.

**Alternatives considered**: All labels from the backend (a second copy of what the dashboard has, and
a request before any screen can be shown).

## R6. Text that is saved and read by many people

| Text | Language |
| --- | --- |
| Titles of tasks the system creates (inspection, room change, cancellation request) | Hotel default |
| Insights and recommendation reasons | Hotel default |
| Escalation details the system adds; the guest's own words stay as written | Hotel default |
| Starter teams, categories, room types and roles | Hotel default |
| Import row problems and warnings | The user who uploaded the file |
| Notices and staff emails | Each recipient (already so) |
| Activity log | Codes, named in the reader's language (R5) |

**Rationale**: One saved text cannot follow every reader. The hotel's language is the one its team
shares (FR-020, FR-023). System task titles are covered by FR-030.

## R7. Starter content is found by name

**Finding**: `HotelOperationalDefaults` runs when a hotel is created and finds its teams by English
name. The setup presets reuse those teams by name. A hotel created in English that then switches to
Arabic would get a second Housekeeping team.

**Decision**: Look a default up by its name in either language, and create it in the hotel's language.
Slugs come from the item's key, not its Arabic name. Existing records are never renamed.

**Language at creation**: The defaults are written the moment the hotel is, so its language must be
known before the insert. Three places create a hotel: the super admin's hotel form, the first hotel of a
new account, and self-registration. Each takes an optional `language`, checked by the settings catalog's
own rule. `SettingsWriter::start()` validates the starting values and puts them in the unsaved record, so
nothing else writes `settings`. With no value the hotel stores none and inherits its account's.

**Alternatives considered**: Renaming untouched defaults later (staff may already use them, and the
system cannot tell a chosen name from a default one).

## R8. AI

**Decision**:
- `InsightsAgent` and `RecommendationAgent` get one instruction: write staff text in the hotel's
  default language. Codes, ids and categories stay in English.
- The advisor's run is wrapped in English (`AdvisorTurn`), whatever `X-Locale` says. What the model reads stays
  the same as today, so existing baselines stay valid.
- The advisor replies in the language of the message. When that is unclear (an image, a number), it
  uses the user's language instead of English (FR-021).
- A recommendation's reason may now be Arabic when the concierge reads it. The concierge still answers
  in the guest's language, and `ReplyLanguageGuard` still checks it.

**Evaluation**: Existing cases cover only the advisor and the concierge. Insights and recommendations
are checked by hand in both languages. A paid concierge run needs the owner's agreement.

## R9. Guest messages

**Finding**: Guest texts pass their language explicitly, so a staff member's `X-Locale` does not reach
them. There are two gaps on WhatsApp: the "unavailable" reply is English only, and replies to a paired
staff member about credits or the plan ignore their language.

**Decision**: Keep the explicit rule and protect it with `GuestLocaleTest`. Fix the two gaps with the
rules already used beside them: the guest's language, and the staff member's.

## R10. Emails to staff

**Finding**: Notices already use each recipient's language. The invitation and password reset emails
are English, and the shared email layout has no right-to-left version. `PlatformAlertNotification` is an
operational alert and stays in English.

**Decision**: Translate them, publish the framework's email layout with the direction set from the
language, and add `lang` to the invitation and reset links so the page opens in the same language.

## R11. Files

**Decision**:
- **Exports**: Column keys stay in English inside the code, because date formatting finds columns by
  them. Only the written heading and values are translated. Excel sheets are set right to left; CSV
  already has the marker that keeps Arabic readable. SQL exports do not change.
- **Imports**: Add the Arabic headings and statuses to the existing synonym lists. The sales template
  accepts and offers both. A test exports in Arabic and checks every matching heading is recognised.

## R12. Digits

**Decision**: The dashboard turns Arabic-Indic digits into Western ones in number, date and phone
fields before sending. The API does not rewrite input: a general conversion would also change notes and
messages, which must stay as typed (FR-019). Imports and phone numbers already accept both kinds, and tests keep it so.
Backend dates written in Arabic use Western digits, as vouchers do.

## R13. Super admin language

**Finding**: Personal settings are a hotel route, and a super admin's own token is refused there.

**Decision**: Add `PATCH /api/superadmin/settings/me`. `GET /api/user` already returns `locale` and
`locale_choice` for them. During a support session the dashboard keeps its current language and saves
nothing.

## R14. Dashboard approach (recommendation to the frontend)

**Decision**: Recommend `next-intl` without a language in the URL, the language in a cookie read by the
root layout, and the same language given to the component library, using `ar` with Western digits and
the Gregorian calendar.

**Rationale**: The cookie lets the first page arrive in the right language and direction, with no flash.
Refreshing after a change keeps typed form values. Links stay the same in both languages. The Arabic
font is already loaded.

**Trade-off**: Reading a cookie in the root layout makes pages render on request. The dashboard already
runs as a server, so this is acceptable; the frontend session confirms it.

**Layout**: About 290 left/right styles need start/end versions. Lint rules should refuse new ones and
new hard-coded text.

## R15. Keeping it complete

**Decision**: `TranslationCompletenessTest` fails by name when a sentence passed to `__()` has no
Arabic, when a keyed file differs between languages (keys or placeholders), when a controller, request
or user-facing exception holds a plain sentence, or when a permission, event or exported status has no
name in either language. Texts for developers (evals, console, guards against misuse) are excluded by
folder or by a short list with reasons. Folders not yet reached are listed as pending, and the list is
empty at the end of Stage 5.

## R16. Found while building Stage 1

- `app()->setLocale()` also rewrites `config('app.locale')`, which `User::preferredLocale()` used as its
  last fallback. The fallback is now the constant `Locale::DEFAULT`, so one request's language cannot
  become a user's.
- Guest booking and request emails, and platform alerts, go to an address, not a user, so nothing chose
  their language. Each of those notifications now sets its own.
- Until T051, a dashboard in Arabic makes the advisor's tools answer the model in Arabic. The advisor
  still replies in the language of the message.

## R17. Found while building Stage 2

- The system also writes a booking's cancellation reason when its reservation ends, and a reservation
  payment's item. The whole team reads both, so they are in the hotel's language, like task titles.
- WhatsApp pairing replies and the "too many messages" notice come from Meta's request, which has no
  `X-Locale`. They now use the language of the person they go to.
- The "something went wrong" (`FAILED_REPLY`) and "not paired" WhatsApp replies are still English only.
  T033 does not name them.

## R18. Found while building Stage 3

- A permission is named by its action ("View"), so `labels.permissions` is keyed by action, not by permission.
- The page the payment provider shows has a language of its own (`lang`, else the browser's). It is now an
  argument of `PaymentGateway::checkout()`, so our own refusals follow `X-Locale`.
- The void reason written when an owner picks another plan is saved on the order, so it is in the account's
  default language (`Locale::forAccount()`).
- Slugs of new preset activity categories come from the item key, so "Spa & wellness" is `spa-and-wellness`, no
  longer `spa-wellness`. Existing records keep theirs.
- Activity log filters and notice preferences refused by the API still show codes in Arabic. The dashboard only
  offers valid choices, so nobody meets them there.

## R19. Found while building Stage 4

- An admin's WhatsApp photo with no caption was given an English request of ours before the advisor saw it, so it was
  always answered in English. The advisor turn now adds that request itself, after choosing the language, and the
  reply-language guard ignores it. The tool router then also takes its image path, which saves one small model call.
- Eastern digits (٢٠٤) match `\p{Arabic}`, so a number alone counted as an Arabic message. Letters are checked first.
- The Confirm and Cancel buttons answer in the language the question was asked in, which spec 043 already keeps.
- `app/Ai/` holds only what the model reads, so `TranslationCompletenessTest` lists it as English on purpose.

## R20. Found while building Stage 5

- Arabic exports write amounts with Western digits, but Arabic files from elsewhere may use `٫`, `٬` or `،`. The reservation
  import dropped them as noise, so "١٢٫٥٠" was read as 1250. They are now read as `.`, `,` and `,`.
- One Arabic word is typed in several ways ("الأول", "الاول"; "ملغى", "ملغي"; with or without vowel marks). `ArabicText::fold()`
  makes them one when headings, statuses and yes/no are compared. Saved text is never folded.
- In Excel, a CSV opens left to right and shows long phone numbers as 2.01E+11, and date columns of an Excel export open too
  narrow (`####`) until widened. Both are the same in English, so they were left.
- The cancellation reason written on an imported booking is read by the whole team, so it is in the hotel's language.
- The `FAILED_REPLY` and `NOT_PAIRED_REPLY` constants are gone: the texts are in `lang/{en,ar}/concierge.php`.
- An exported "Rooms" column (room numbers) is read by the import as the number of rooms, in both languages. This was so
  before; the Arabic heading keeps the same meaning as the English one.
- Texts left in English on purpose: Meta's webhook answers, the reasons stored with a pitch decision, payment provider
  errors, and alerts to the platform owner. None reaches a hotel or a guest.
