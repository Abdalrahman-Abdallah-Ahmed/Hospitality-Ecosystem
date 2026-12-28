# Frontend changes: full Arabic support

Read by the `frontend-apply-changes` skill ([tasks.md](tasks.md), T071), one section per released stage.
Rules for every stage: [contracts/dashboard.md](contracts/dashboard.md). API:
[contracts/localization-api.md](contracts/localization-api.md). Arabic words: the term list in the
backend's `docs/localization.md`.

## Stage 1: foundation, language choice and sign-in

Do these in order. The backend must be live first.

1. **Reasons before language**
   - [ ] Replace the three message comparisons with `body.reason`: `super_admin_token` in
     `src/lib/http.ts`, `unauthorized` in `src/components/users/userRefusal.ts`, `account_has_owner` in
     `src/components/users/UserAccessModal.tsx`. Nothing may compare a `message` after this
2. **Base**
   - [ ] Add the translation library (`next-intl` without a language in the URL is recommended) with `en`
     and `ar` files, and a check that both have the same keys and placeholders
   - [ ] Right `lang` and `dir` on `<html>` in the first response, no flash; the component library gets the
     same language, with Western digits and the Gregorian calendar
   - [ ] Send `X-Locale` from `apiFetch`, `apiUpload` and the direct sign-in, register and reset calls
3. **Choosing**
   - [ ] Before sign-in: the link's `lang`, else the language saved on the device, else the browser's if it
     is Arabic or English, else English. After sign-in: `user.locale`
   - [ ] A switcher on every screen and on the sign-in pages. It shows at once, keeps typed form values,
     and saves to `PATCH /api/settings/me`, or `PATCH /api/superadmin/settings/me` for a super admin
   - [ ] In a support session keep the current language and save nothing. If saving fails, keep the
     language on screen and say it was not saved
   - [ ] Personal settings: "Language" now covers the screens too, not only notices
4. **Language of a new hotel**
   - [ ] An optional `language` field on the super admin's account and hotel forms, and `hotel.language` on
     registration, which starts as the language on screen
5. **Shared layout and first screens**
   - [ ] Shared components, sidebar, header and dialogs use start and end instead of left and right; only
     icons that show a direction are mirrored; no state or id depends on a translated label
   - [ ] `dir="auto"` for text people typed; phone numbers, emails, links, codes and times stay left to right
   - [ ] Number, date and phone fields accept ٠–٩ and ۰–۹ and send 0–9
   - [ ] Translate login, two-factor, register, forgot and reset password, and the two-factor setup screen
   - [ ] Lint refuses new hard-coded text and left/right styles in translated files
6. **Tests**
   - [ ] Playwright: sign in in Arabic; an invitation link with `lang=ar`; switch with an unsaved form
     open; two users with different languages; no overflow at phone, tablet and desktop widths

Other screens stay in English inside the right-to-left layout until their stage.

## Stage 2: daily work

Do these in order. The backend must be live first; nothing in step 1 breaks before you do it.

1. **Codes before language.** Five places read part of an English text. Replace each:
   - [ ] `clashReservationCode()` in `src/lib/roomAssignment.ts`: `reasons[field].code === 'room_booked'`, with
     `reservation_code` and `room_number` beside it. `RowError` in `AssignRoomsDialog.tsx` may still split the
     message at the code: it is in the Arabic text too
   - [ ] `checkedInRoomNumber()`: `room_checked_in`, with `room_number`
   - [ ] `isRoomRaceMessage()`: `room_just_taken`
   - [ ] `isCapacityError()` in `src/lib/reservationRooms.ts`: `party_too_large`, with `adults`, `children`,
     `max_occupancy` and `adult_capacity`
   - [ ] `isMemoryRequest()` in `src/components/tasks/TaskModal.tsx`: `task.memory_request !== null`
   - [ ] Tell the backend session when this is live. These five texts stay in English until then

   `reasons` is a new part of the `422` body, with the same keys as `errors`:

   ```json
   { "reasons": { "rooms.0.room_id": { "code": "room_booked", "room_number": "204", "reservation_code": "RES-0042" } } }
   ```

2. **Screens**
   - [ ] Translate reservations, front desk (arrivals, check-in, check-out, no-show, room moves), rooms and room
     types, availability, housekeeping, maintenance, tasks and teams, activities, bookings and cancellation
     requests, guests, conversations and memories, sales, and WhatsApp pairing
   - [ ] Their status, priority, kind, channel and category labels, with the words in the backend's
     `lang/ar/words.php`
   - [ ] Show `message`, `errors` and `warnings` as received
3. **Text people or the system wrote**
   - [ ] `dir="auto"` on task titles and descriptions, notes, reasons, guest names, activity names and
     messages. Task titles the system writes are in the hotel's language, not the reader's
4. **Tests**
   - [ ] Playwright in Arabic: create a reservation, assign a room, check in, pay, check out; one mistake per
     form; the clash link, the "Move guest" shortcut and "Save anyway" still work in both languages

## Stage 3, part 1: home page

No earlier stage named it. The backend messages it shows are translated; the rest is the frontend's own text.

- [ ] `app/dashboard/page.tsx`, `src/components/dashboard/AiInsightsCard.tsx`, `StaffAssignmentsCard.tsx` and
  `InsightSources.tsx`: every title, label, empty state and button
- [ ] Reuse the reservation, stay, task status and priority labels Stage 2 added
- [ ] `dir="auto"` on guest names, task titles, and insight titles and descriptions. Insights stay in English until
  Stage 4

## Stage 3, part 2: hotel administration

The backend must be live first. Everything here is additive: no code, field or status changed.

1. **Names now come from the backend, in the language of `X-Locale`**
   - [ ] Role editor: show the `label` of each group and permission from `GET /api/permissions`
   - [ ] Activity log and record history: each entry has `labels`. Show `labels.event`, `labels.fields[name]` and
     `labels.values[field][value]`, and the value as received when it has no label (text people typed). Show
     `labels.reason ?? reason`. `EVENT_LABELS`, `REASON_LABELS` and `humanize()` in
     `src/components/activity-log/activityLogDisplay.ts`, and `verbLabel()` in `src/components/common/RecordHistory.tsx`,
     are then not needed for events, fields and reasons

     ```json
     { "labels": { "event": "عُدّل الحجز", "reason": null, "fields": { "status": "الحالة" },
       "values": { "status": { "pending": "قيد الانتظار", "confirmed": "مؤكد" } } } }
     ```

   - [ ] Its filters: `GET /api/event-log/filters` has `labels.event_types` and `labels.subject_types`, by code. Keep
     filtering by the codes. Actor kinds, results and AI categories stay your own labels
   - [ ] Usage and credits: show the `label`, `basis`, `note` and `delivered_reason` received
   - [ ] Load permissions, the activity log, record history, settings and usage again after a language change
2. **Setup wizard**
   - [ ] Item names and descriptions, in the catalog and after applying, are in the **hotel's** default language, because
     those names are saved. Show them as received, with `dir="auto"`
   - [ ] `reason` of the recommendation follows `X-Locale`, so `RECOMMENDATION_COPY` in `PresetReviewStep.tsx` can go
   - [ ] Translate the questions, preset names, numbering formats, steps and undo blockers: the backend sends only codes
3. **Screens**
   - [ ] Translate setup, hotel and account settings, users, staff roles, hotel policies, activity log, record history,
     notifications, billing (plans, orders, payments, top-ups), credits, usage, reports, knowledge documents and articles,
     and voucher templates
   - [ ] Use the words of the backend's `lang/ar/labels.php` and `lang/ar/settings.php` for the labels you keep
   - [ ] Show `message` and `errors` as received
4. **Text people or the system wrote**
   - [ ] `dir="auto"` on role, team, category, policy, article and document names, typed reasons, order reasons and notices
   - [ ] Emails, IP addresses, order references, amounts and times stay left to right
5. **Tests**
   - [ ] Playwright in Arabic: run the setup wizard, edit a role, save a setting with one mistake, read an old activity log
     entry in both languages, choose a plan

## Stage 4: AI insights and recommendations

The backend must be live first. Everything here is additive: no code, field or status changed, and no English text the
dashboard compares.

1. **What the AI wrote**
   - [ ] Insight `title` and `description`, and recommendation `reason`, are in the **hotel's** default language, not the
     reader's. Older ones keep the language they were written in. Show them as received, with `dir="auto"`, and never
     offer to translate them
   - [ ] `category`, `insight_type`, `status`, `source`, `evidence_level` and citation `source_type` and `scope` are still
     codes. Translate them with your own labels, using the words of `lang/ar/labels.php`
   - [ ] Citation titles and locations, guest names and activity names: `dir="auto"`
2. **AI advisor**
   - [ ] The reply is in the language of the admin's message, and in their own language for a number or an emoji.
     `X-Locale` does not change it. Each bubble needs `dir="auto"`
   - [ ] Confirm and Cancel, their list heading and the countdown: use `pending_confirmation.locale`, so the buttons match
     the question. Item `summary` texts as received
   - [ ] Translate the empty state, history, rename and delete dialogs, and suggestions
3. **Screens**
   - [ ] Translate insights, the recommendation list and approval queue, bulk decisions, outcomes, conversion analytics
     and the proactive message log. A proactive message's `body` is in the guest's language: `dir="auto"`
   - [ ] Bulk decide: `skipped[].reason` is a code (`not_found`, `already_decided`), so its text is yours
   - [ ] Show `message` and `errors` as received
4. **Tests**
   - [ ] Playwright in Arabic: approve and reject a recommendation, approve one already decided (Arabic error), generate
     for a hotel with no activities (the notice still offers to add them), ask the advisor in Arabic and in English,
     confirm and cancel an action

## Stage 5: files and platform screens

The backend must be live first. Everything here is additive: no code, field or status changed.

1. **One reason before language**
   - [ ] `src/components/hotels/HotelModal.tsx` looks for "account-wide role" in the message when a hotel can't be moved.
     Read `body.reason === 'staff_have_account_role'` (`422`) instead
   - [ ] Tell the backend session when this is live. That one sentence stays in English until then

     ```json
     { "message": "This hotel has staff attached to its account. …", "code": 422, "body": { "reason": "staff_have_account_role" } }
     ```

2. **Files**
   - [ ] Send `X-Locale` on every download too: the four list exports, `GET /api/reservation/imports/{id}/report` and
     `GET /api/sales/import/template`. File names do not change. SQL exports are the same in both languages
   - [ ] Import screens (upload, column mapping, progress, history, report, sales import): translate your own texts. Labels
     for `status`, `stage`, `outcome` and warning `code` are yours; use the words of `lang/ar/words.php`
     (`import_outcomes`, `import_stage`)
   - [ ] Mapping screen: show `fields[].label` as received, and load the preview again after a language change. `key` is
     the code to send back
   - [ ] `reason`, `warnings[].message` and `failure_reason` are in the language of the person who **uploaded** the file, and
     stay so. Show them as received, with `dir="auto"`
   - [ ] Row `fields` and sales `errors[].column` are codes: label them yourself. File names, headers and samples from the
     file: `dir="auto"`
   - [ ] Any help text that lists the accepted headings may say that Arabic and English both work, also in one file
3. **Platform screens**
   - [ ] Translate accounts, hotels, users and access, plans and versions, subscriptions, orders, payments, payment events,
     overdue accounts, credits, rate sets, top-up packs, exchange rates, AI cost, usage, global knowledge, rebuilds, memory
     extractions, the dashboard and support sessions
   - [ ] AI cost: show `notes`, `unattributed.note`, `unpriced_models[].note`, `margin_basis` and
     `margin_unavailable_reason` as received. `cost_basis` is a code (`measured`, `estimated`, `mixed`, `no data`)
   - [ ] In a support session keep the current language and save nothing (Stage 1 rule)
   - [ ] `dir="auto"` on account, hotel, plan and user names, typed reasons and notes. Emails, slugs, references, model
     names, amounts and dates stay left to right
   - [ ] Show `message` and `errors` as received
4. **Tests**
   - [ ] Playwright in Arabic: export a list and check the request carries `X-Locale: ar`; map and import a file with Arabic
     headings and one bad row; download the sales template; move a hotel that is refused for `staff_have_account_role` and
     see the help link in both languages; start and end a support session
