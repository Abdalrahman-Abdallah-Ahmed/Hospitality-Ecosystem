# Feature Specification: Full Arabic Support

**Feature Branch**: `053-full-arabic-support`

**Created**: 2026-12-26

**Status**: Draft

**Input**: User description: "plan full Arabic support for the dashboard and all of the system"

## Context

The system already speaks Arabic and English to guests: the WhatsApp concierge, booking updates,
proactive messages and vouchers. Staff notices and the AI advisor also work in both languages. A user
can already choose a language, but it changes only their notices.

Everything else staff see is English only: every dashboard screen, most confirmations and errors, the
names of permissions and statuses, exported files, and the insights and recommendations the AI
writes. Staff who read only Arabic cannot use the dashboard without help.

## Clarifications

### Session 2026-12-26

- Q: Which screens should be in Arabic? → A: All of them, hotel and super admin. The hotel screens
  are delivered first.
- Q: How should names and descriptions typed by a hotel work? → A: Shown as typed. One text per
  record, displayed correctly in either direction, with no second language field and no translation.
- Q: Which digits do Arabic screens use? → A: Western digits (123), as Arabic vouchers do today.
- Q: How does a new hotel get its language, since its default teams are created with it? → A: The forms
  that create an account or a hotel, and self-registration, get an optional language field.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Do daily hotel work in Arabic (Priority: P1)

A receptionist chooses Arabic. The dashboard turns to Arabic and reads from right to left. They
create a reservation, assign a room, check the guest in, record a payment and complete a task without
meeting English system text.

**Why this priority**: This is the main gap. Daily work is where most staff spend their time.

**Independent Test**: With a user set to Arabic, complete the daily work above, including one
deliberate mistake on each form, and look for English system text or a broken layout.

**Acceptance Scenarios**:

1. **Given** a user working in English, **When** they choose Arabic, **Then** the screen they are on
   changes to Arabic and right to left, and stays so on every later screen.
2. **Given** a user working in Arabic, **When** they save a form with a missing or wrong value,
   **Then** the error is in Arabic and names the field as its label does.
3. **Given** a user working in Arabic, **When** an action succeeds, is refused for lack of
   permission, or fails, **Then** the message is in Arabic.
4. **Given** a user working in Arabic, **When** they open a list, **Then** its headings, filters,
   statuses, dates, amounts and empty state are in Arabic, with Western digits.
5. **Given** a user working in Arabic, **When** a screen shows a phone number, email address, booking
   reference or currency code, **Then** its characters are in the right order inside the Arabic text.
6. **Given** a user working in English, **When** they use any screen, **Then** it looks and works as
   it did before this feature.

---

### User Story 2 - Get the right language without asking (Priority: P1)

A new employee of a hotel whose default language is Arabic opens their invitation, sets a password
and signs in. Every step is in Arabic. A colleague at the same hotel prefers English, chooses it once,
and gets English on every device.

**Why this priority**: Without it, an Arabic reader must first get through English screens to find the
language choice.

**Independent Test**: Create a hotel in Arabic, invite a user to it, follow the invitation to the
dashboard, then change the language and sign in on a second device.

**Acceptance Scenarios**:

1. **Given** a user who never chose a language, **When** they sign in, **Then** the dashboard uses
   their home hotel's default language.
2. **Given** a user who chose a language, **When** they sign in on another device, **Then** the
   dashboard uses that language.
3. **Given** a visitor who is not signed in, **When** they open the sign-in page, **Then** it uses the
   language last chosen on that device, else the browser's if it is Arabic or English, else English,
   and they can switch it there.
4. **Given** a user who changes language from the dashboard, **When** their next notice or email
   arrives, **Then** it is in the new language.
5. **Given** two users of one hotel with different languages, **When** both work at the same time,
   **Then** each sees only their own language.
6. **Given** a super admin creating a hotel, or an owner registering one, **When** they choose Arabic,
   **Then** the hotel's default language is Arabic from the start.

---

### User Story 3 - Manage the hotel in Arabic (Priority: P2)

A hotel admin sets up the hotel, edits settings, builds a staff role, reviews the activity log, and
manages the plan and credits in Arabic.

**Why this priority**: Fewer people use these screens, and less often, but an Arabic-reading admin
cannot run the hotel without them.

**Independent Test**: With an admin set to Arabic, go through setup, every settings section, the role
editor, the activity log, reports and billing.

**Acceptance Scenarios**:

1. **Given** an admin working in Arabic, **When** they edit a staff role, **Then** every permission
   and group has an Arabic name.
2. **Given** an admin working in Arabic, **When** they open the activity log, **Then** events, field
   names and status values are in Arabic, including events recorded before this feature.
3. **Given** the same event, **When** an English-reading admin opens it, **Then** they read it in
   English.
4. **Given** an admin working in Arabic, **When** they open a chart or report, **Then** its titles,
   labels and legends are in Arabic and readable.

---

### User Story 4 - Read AI insights and recommendations in Arabic (Priority: P2)

The manager of an Arabic hotel opens the dashboard and reads the AI's insights and recommendations
in Arabic.

**Why this priority**: English AI text in an Arabic dashboard is an obvious gap, but daily work does
not depend on it.

**Independent Test**: Set a hotel's default language to Arabic, generate insights and
recommendations, and read them.

**Acceptance Scenarios**:

1. **Given** a hotel whose default language is Arabic, **When** new insights or recommendations are
   generated, **Then** the text written for staff is in Arabic.
2. **Given** the hotel later changes its default language, **When** older insights are opened,
   **Then** they stay in the language they were written in and display in the right direction.
3. **Given** a recommendation is sent to a guest, **When** the guest receives it, **Then** its
   language follows the guest's language as it does today, not the hotel's.

---

### User Story 5 - Work with files in Arabic (Priority: P3)

A user working in Arabic exports the reservations list and opens it in a spreadsheet. The headings
and statuses are Arabic and readable. They later import a file with Arabic headings.

**Why this priority**: Files leave the dashboard and are shared, but there is a workaround.

**Independent Test**: Export each list in each offered format as an Arabic user, open the files, and
import a file with Arabic headings.

**Acceptance Scenarios**:

1. **Given** a user working in Arabic, **When** they export a list, **Then** headings and status
   values are in Arabic and the file opens with readable Arabic text.
2. **Given** an import file with this system's Arabic or English headings, **When** it is uploaded,
   **Then** its columns are recognized the same way.
3. **Given** an import with problems, **When** a user working in Arabic reviews it, **Then** each
   problem is explained in Arabic and points to the right row.

---

### User Story 6 - Run the platform in Arabic (Priority: P3)

A super admin chooses Arabic and manages accounts, plans, payments, AI cost and global knowledge in
Arabic.

**Why this priority**: It affects only the platform's own team, and no hotel waits for it.

**Independent Test**: With a super admin set to Arabic, go through every platform screen and start and
end a support session.

**Acceptance Scenarios**:

1. **Given** a super admin, **When** they choose a language, **Then** it is saved to their own account
   and used on every platform screen.
2. **Given** a super admin working in Arabic, **When** they start a support session as an
   English-reading user, **Then** the screens stay in Arabic, and that user's own language is
   unchanged.

---

### Edge Cases

- A text has no Arabic version: the English text is shown, never a blank or an internal code, and the
  gap is caught before release.
- Hotel text is in the other language, or mixes both (an English activity name in an Arabic
  sentence): each piece reads in its own direction and punctuation stays in place.
- A user types Arabic-Indic digits (٠١٢٣) in a number, date or phone field: they are read as the same
  Western digits.
- A user changes language with an unsaved form open: what they typed is kept.
- A hotel changes its default language: users who made their own choice are not affected.
- A stored message was written before the user changed language (an older notice): it stays as it was.
- An Arabic text is longer than the English one: buttons, table headings and menus stay readable at
  phone and desktop widths.
- Arabic counts have several plural forms (one, two, a few, many): counts use the correct form.
- Someone searches for an Arabic name with a different spelling of the same letters (أحمد / احمد):
  search works as it does today. Improving it is out of scope.

## Requirements *(mandatory)*

### Functional Requirements

**Choosing the language**

- **FR-001**: The system MUST offer Arabic and English to every user, including super admins.
- **FR-002**: Users MUST be able to change language from any dashboard screen and before signing in.
- **FR-003**: There MUST be one language choice per user, covering the dashboard, messages, notices,
  emails and exports. The existing personal language setting becomes that choice.
- **FR-004**: A user with no choice of their own MUST get their home hotel's default language, else
  English.
- **FR-005**: Before sign-in, the language MUST be the last one chosen on that device, else the
  browser's when it is Arabic or English, else English. After sign-in, the user's own language applies.
- **FR-006**: Changing language MUST take effect at once and MUST NOT lose what the user has typed.
- **FR-007**: Changing language MUST NOT need any permission and MUST affect only that user.
- **FR-008**: During a support session, the screens MUST keep the super admin's language, and the
  session MUST NOT change the language of the user acted for.

**Screens**

- **FR-009**: All text the system itself writes on every hotel and platform screen MUST be available
  in Arabic and English. This includes menus, labels, hints, confirmations, empty states, page titles
  and text read by screen readers.
- **FR-010**: In Arabic, the whole layout MUST run right to left, including menus, tables, forms,
  dialogs, calendars, and icons that show a direction. Icons with no direction MUST NOT be mirrored.
- **FR-011**: Phone numbers, email addresses, links, references, codes and times MUST keep their
  left-to-right order inside Arabic text.
- **FR-012**: Dates, times, amounts and counts MUST follow the user's language, always with Western
  digits and the Gregorian calendar. Currency rules (spec 052) do not change.
- **FR-013**: Number, date and phone fields MUST accept Arabic-Indic digits and save them as Western
  digits.

**Messages from the system**

- **FR-014**: Every message a user can see after an action MUST be in their language: success,
  validation, sign-in, permission, not found, subscription, credit limit and unexpected errors.
- **FR-015**: Validation messages MUST name a field with the same words as its label.
- **FR-016**: Names the system defines, such as statuses, types, permissions, usage features and event
  names, MUST be shown in the user's language. Their stored values MUST NOT change.
- **FR-017**: The activity log and record history MUST be shown in the reader's language, whatever the
  language of the person who acted. Recorded events MUST NOT be rewritten.
- **FR-018**: All emails to staff MUST be in the recipient's language, including invitation, password
  reset and billing emails, with Arabic emails laid out right to left.

**Text written by people and by AI**

- **FR-019**: Text typed by hotels, staff and guests MUST be shown as typed, in the direction of its
  own language. The system MUST NOT translate it or ask for a second version.
- **FR-020**: New insights, recommendations and other AI text generated in advance for staff MUST be
  written in the hotel's default language. Text already generated MUST stay as it is.
- **FR-021**: The AI advisor MUST keep replying in the language the user writes in. When that cannot
  be told, it MUST use the user's language.
- **FR-022**: The language of guest messages, concierge replies and vouchers MUST keep following
  today's rules. A staff member's language MUST NOT change what a guest receives.
- **FR-023**: Starter content the system creates for a hotel, such as default teams, categories and
  roles, MUST be created in the hotel's default language. After that it is hotel text (FR-019).
- **FR-029**: Creating an account or a hotel, and self-registration, MUST offer a language. A hotel with
  none given MUST use its account's language, else English.
- **FR-030**: Titles and descriptions of tasks the system creates MUST be written in the hotel's default
  language, because the whole team reads them. Existing tasks MUST NOT be rewritten.

**Files**

- **FR-024**: Exports MUST use the language of the user who asks for them, for headings and
  system-defined values, and Arabic text MUST be readable when the file is opened. SQL exports are for
  other systems and MUST NOT change.
- **FR-025**: Imports MUST recognize the system's own column headings and status values in both
  languages, and explain problems in the user's language.

**Quality over time**

- **FR-026**: A missing translation MUST show the English text and MUST be detected by an automatic
  check before release.
- **FR-027**: A fluent Arabic speaker MUST approve the Arabic wording, using one agreed list of hotel
  terms so the same thing has the same name everywhere.
- **FR-028**: Language MUST NOT affect access, calculations, stored statuses, or how other systems
  connect to this one.

### Key Entities

- **User language**: The user's own choice of Arabic or English, or none. Already exists for notices;
  now covers everything the user sees, and exists for super admins too.
- **Hotel default language**: Already exists. Used for users with no choice, AI text for staff, and
  starter content.
- **Term list**: The agreed Arabic name of each hotel term (reservation, stay, check-in, voucher and
  so on), used across screens, messages and emails.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: In a hotel whose default language is Arabic from the start, a walk through every hotel and
  platform screen in Arabic finds no English system text, apart from the product name and codes. In a
  hotel with another default language, only text saved in that language (FR-020, FR-023, FR-030) may
  appear in it.
- **SC-002**: Staff who read only Arabic can create a reservation, check a guest in, record a payment
  and complete a task without help, with at least 90% succeeding on the first attempt.
- **SC-003**: A user can switch language in at most two clicks from any screen, and sees the change in
  under 2 seconds.
- **SC-004**: No Arabic screen has overlapping, cut-off or wrongly mirrored content at phone, tablet
  and desktop widths.
- **SC-005**: At each release, every text in the parts delivered so far exists in both languages,
  confirmed by the automatic check. After the last part, this covers the whole system.
- **SC-006**: A fluent Arabic speaker approves the wording of all screens, messages and emails.
- **SC-007**: Every existing daily task still works in English with the same steps and results.

## Assumptions

- Arabic means clear Modern Standard Arabic, understood across countries, not a dialect. Guest-facing
  Arabic keeps its current tone.
- Only Arabic and English are offered. Adding a third language later should need only its texts and
  rules, but no other language is part of this feature.
- Delivery follows the priorities: hotel daily work and language choice first, then hotel management
  and AI text, then files and platform screens. Until a part is delivered, its screens stay in English.
- Dates use the Gregorian calendar. The Hijri calendar is out of scope.
- The week's first day and the currency format do not become new settings.
- Technical logs, developer documentation and the platform's operational alert emails (stuck queues,
  failing jobs) stay in English.
- There is no production data, so existing records are not converted.
- The dashboard is a separate project. Its work is handed over once the backend part is ready.
- The project owner approves the Arabic wording, or names someone who does.
- Changes to AI instructions are measured by the paid AI evaluations only if the owner agrees to run
  them.

### Out of Scope

- A second language version of hotel content, and automatic translation of it.
- Arabic-Indic digits on screen.
- Smarter Arabic search (matching different spellings of the same letters).
- New guest-facing languages or changes to how a guest's language is chosen.
