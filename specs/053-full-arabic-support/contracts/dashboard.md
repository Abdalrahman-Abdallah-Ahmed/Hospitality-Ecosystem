# Contract: Dashboard

What the dashboard must do. The frontend session decides how. Handed over by stage with
`frontend-apply-changes`.

## Language

1. Before sign-in: the `lang` in the link, else the language saved on the device, else the browser's if
   it is Arabic or English, else English.
2. After sign-in: `user.locale`. Save it on the device too.
3. The switcher is on every screen and on the sign-in pages, at most two clicks away.
4. A change shows in under 2 seconds and keeps what is typed. It is saved to `/api/settings/me`, or
   `/api/superadmin/settings/me` for a super admin.
5. In a support session, keep the current language and save nothing.
6. If saving fails, keep the new language on screen and say it was not saved.

7. The super admin's account and hotel forms and the registration form have a language field. On
   registration it starts as the language on screen; on the hotel form, as the account's.

## Requests

- Send `X-Locale` on every call: `apiFetch`, `apiUpload` and the direct sign-in and reset calls.
- First replace the three message comparisons with `body.reason` (`http.ts`, `userRefusal.ts`,
  `UserAccessModal.tsx`), then start sending the header.
- Show `message` and `errors` as received. Texts the dashboard writes itself are translated there.
- Loaded data that holds labels (permissions, activity log) is loaded again after a language change.

## Layout and format

- `<html>` has the right `lang` and `dir` in the first response, with no flash.
- Use start and end instead of left and right. Mirror only icons that show a direction.
- Text typed by people uses `dir="auto"`. Phone numbers, emails, links, codes and times stay left to
  right.
- Dates, amounts and counts use the chosen language, Western digits and the Gregorian calendar.
- Number, date and phone fields accept ٠–٩ and ۰–۹ and send 0–9.
- Counts use the Arabic plural forms.
- No state or element id may depend on a translated label (the sidebar uses `group.label` today).

## Checks

- Lint refuses new hard-coded text and left/right styles.
- A check fails when the two language files differ in keys or placeholders.
- Playwright runs the daily tasks in both languages, and looks for overflow at phone, tablet and
  desktop widths.
