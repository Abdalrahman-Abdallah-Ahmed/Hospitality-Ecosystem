# Feature Specification: Settings Module — Account, Hotel and Personal Settings

**Feature Branch**: `039-settings-module`

**Created**: 2026-12-09

**Status**: Draft

**Input**: User description: "Settings module: one unified settings surface for personal (per user), account (owner, all hotels) and hotel (per property) settings, delivered in four prioritized phases. P1 unified surface and inheritance; P2 AI concierge (persona, hours and handoff, proactive messaging, hotel-wide daily AI message cap to control credits) and invoice/receipt; P3 notification settings (hotel kinds on/off and email defaults, personal quiet hours); P4 personal security (change password, sessions, two-factor, login alerts)."

## Context

Today a hotel's settings are spread over several places: the hotel record (branding, AI
preferences, proactive messaging, guest memories, housekeeping and maintenance defaults,
inspection required), the hotel policy screen, and each user's notification email choices.
The account (all hotels of one owner) has a settings field that nothing uses. Users have no
personal settings beyond notification email, and cannot change their password or see their
sessions without logging out.

Nothing stops the AI concierge from spending a hotel's credits in one busy day: the only
limit is the existing per-guest proactive cap (1–3 hotel-started messages per guest per day),
which does not cover replies and does not limit the hotel as a whole.

This feature gives every user one Settings area with three levels:

| Level | Who edits | What it holds |
|---|---|---|
| **Account** | The account owner | Defaults every hotel of the account inherits |
| **Hotel** | Admins, and employees whose staff role grants the section | The hotel's own values; any inheritable field may override the account default |
| **Personal** | Each user, for themselves only | Language, notification quiet hours and email choices, security |

### Sections

| Section | Level | Phase | Contents |
|---|---|---|---|
| General | Account, Hotel | P1 | Branding (inherited); currency and timezone (hotel-only; the account values only pre-fill new hotels) |
| Operations | Hotel | P1 | Housekeeping team, cleaning and inspection task categories, maintenance team and task category, inspection required, guest memories on/off |
| AI concierge | Account, Hotel | P2 | Persona and tone, working hours and handoff team, proactive messaging, daily AI message cap |
| Invoice | Account, Hotel | P2 | Number prefix and sequence, legal name, tax ID, footer text, logo |
| Credit budget | Account | P2 | Optional monthly credit limit per hotel; the account's low-balance alert levels |
| Vouchers | Hotel | P2 | Send the voucher email automatically on confirmation; default voucher template per language |
| Language | Account, Hotel, Personal | P3 | Language (English or Arabic) of a user's staff notices; the hotel's default for users who have not chosen |
| Notifications | Account, Hotel, Personal | P3 | Notice kinds on/off and email defaults (account, hotel); email choices and quiet hours (personal) |
| Security | Personal | P4 | Change password, sessions, two-factor, login alerts; owner's two-factor requirement (account) |

Hotel references (teams, task categories) in the Operations section, and the hotel's currency
and timezone, are hotel-specific and are not inherited from the account.

## Clarifications

### Session 2026-12-09

- Q: Outside the hotel's working hours, what should the AI concierge do when a guest writes? → A: The concierge works 24/7; only the daily AI message cap limits its replies. Working hours describe when staff are available and affect handoffs to staff only.
- Q: When the daily AI message cap is reached and a guest writes in, what should the guest receive? → A: A fixed holding message the hotel writes in the AI concierge section, sent without AI or credits, once per conversation per local day; later messages that day go to staff only.
- Q: What escalation triggers should a hotel be able to set, beyond the AI's own judgment? → A: None. The AI keeps deciding when a guest needs a person, as today; only the handoff team is configurable.
- Q: What counts as one message toward the daily AI message cap? → A: One AI reply (or one proactive message) counts as 1, however many WhatsApp messages it is split into.
- Q: Should a hotel's currency and timezone follow the account default, or be set by each hotel only? → A: Hotel-only. The account's default currency and timezone only pre-fill a new hotel; changing them never changes existing hotels.
- Q: Who should receive the "nearing the daily AI message cap" and "cap reached" notices? → A: The hotel's admins and the account owner only; no staff role grants them.
- Q: When the account owner turns on "require two-factor", who must enroll? → A: Every admin of the account, the owner included; employees may enroll on their own but are not required to.
- Q: Which settings beyond the first scope should be added for owners and admins? → A: A monthly credit budget per hotel with owner-set low-balance alert levels (P2), voucher defaults (P2), and each user's staff notice language with a hotel default (P3). Pitching rules, guest data retention, account profile and opt-out keywords stay out.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - One settings area with account defaults that hotels inherit (Priority: P1)

The account owner opens Settings and sets the account's defaults (for example branding and
the AI concierge persona). Each hotel shows every field with its effective value and whether it comes from
the account or was set by the hotel. A hotel admin overrides one field for their property,
and can later reset it so it follows the account again. Settings that today live on the hotel
record (branding, AI preferences, proactive messaging, guest memories, operational defaults)
are read and changed here.

**Why this priority**: Every later section relies on the same three-level structure, the
inheritance rule and the per-section permissions. Without it, each section would invent its
own storage and access rules.

**Independent Test**: As owner, set the account's brand colour; a hotel with no override shows that
colour with source "account"; the hotel admin overrides it, the hotel shows source "hotel";
resetting returns it to the account value. An employee without the section's permission gets
`403`; another hotel's admin cannot read or change it.

**Acceptance Scenarios**:

1. **Given** an account default brand colour of navy and a hotel with no override, **When** the hotel admin reads the General section, **Then** the brand colour is navy with source "account".
2. **Given** that hotel, **When** the admin sets the hotel's brand colour to green, **Then** the hotel reads green with source "hotel" and other hotels of the account still read navy.
3. **Given** the override above, **When** the owner changes the account default to maroon, **Then** the overriding hotel still reads green and the non-overriding hotels read maroon.
4. **Given** the override above, **When** the admin resets the field, **Then** the hotel reads the account value with source "account".
5. **Given** an account default currency of EGP, **When** the owner changes it to USD, **Then** no existing hotel's currency changes, and a hotel created afterwards starts with USD.
6. **Given** an employee whose staff role grants view but not update on the Operations section, **When** they change the inspection-required setting, **Then** the request is refused with `403` and nothing changes.
7. **Given** an admin who is not the owner, **When** they change an account default, **Then** the request is refused; they can read the account defaults.
8. **Given** any settings change, **When** it is saved, **Then** the event log records who changed which section, the fields changed, and their old and new values (secret values excluded).
9. **Given** a hotel admin of hotel A, **When** they try to read or change hotel B's settings, **Then** they cannot see or change them.

---

### User Story 2 - Control the AI concierge, including a daily message cap that protects credits (Priority: P2)

A hotel admin sets how the AI concierge presents itself (assistant name, formal or friendly
tone, greeting, sign-off, the languages it replies in), when staff are available for handoffs
(working hours and an after-hours message) and which team receives handoffs; the AI keeps
deciding on its own when a guest needs a person. Proactive messaging settings are edited here. To keep credit spend
predictable, the admin sets a maximum number of AI messages the concierge may send per day
for the hotel. When the hotel nears the cap staff are warned; at the cap the concierge stops
sending AI messages for the rest of the hotel's day and guests who write in are handed to
staff without spending credits.

The admin also fills the Invoice section (number prefix and next number, legal name, tax ID,
footer text, logo), which the account can default for all hotels, and chooses whether a
reservation's voucher email goes to the guest automatically when it is confirmed.

An owner with several hotels shares one credit balance between them. To stop one hotel using
the whole month's credits, the owner gives any hotel a monthly credit limit, and chooses at
which levels of the account's balance they are warned.

**Why this priority**: The daily cap is the direct answer to unpredictable credit spend; persona
and hours make the concierge fit each property. It depends on the P1 structure.

**Independent Test**: Set a hotel's cap to 10 and send AI messages until 8 have gone: staff
(the hotel's admins and the owner) receive one "nearing the cap" notice. At 10, the next proactive
message is deferred to the next day, the next guest message creates a staff escalation with no
AI call and no credits debited, and the admins and owner receive one "cap reached" notice for the day. The
next local day, the concierge replies again.

**Acceptance Scenarios**:

1. **Given** a hotel with no cap set and none at account level, **When** the concierge sends any number of messages, **Then** no cap applies.
2. **Given** an account default cap of 200 and a hotel override of 50, **When** the hotel's AI sends reach 50 in its local day, **Then** the cap applies at 50.
3. **Given** a cap of 10 and 7 AI messages sent today, **When** the 8th is sent, **Then** the hotel's admins and the owner receive one "nearing the daily AI message cap" notice, and no second one that day.
4. **Given** the cap is reached, **When** a proactive message comes due, **Then** it is deferred to the next local day with a skip reason that names the hotel cap, distinct from the per-guest daily cap.
5. **Given** the cap is reached, **When** a guest sends a message, **Then** no AI call is made, no credits are debited, the guest receives the hotel's cap holding message (once per conversation that day), the conversation is escalated to staff as a request for a person, and the hotel's admins and the owner receive one "daily AI message cap reached" notice for that day.
6. **Given** the cap was reached yesterday, **When** the hotel's local day changes, **Then** the count starts from zero and the concierge replies again.
7. **Given** the cap is lowered during the day below the number already sent, **When** the next AI message would be sent, **Then** the cap applies immediately.
8. **Given** a tone of "formal", the assistant name "Layla" and reply languages English and Arabic, **When** a guest writes in Arabic, **Then** the concierge introduces itself as Layla in a formal tone and replies in Arabic.
9. **Given** working hours 08:00–22:00 and an after-hours message, **When** a guest writes at 23:00 hotel time, **Then** the concierge replies as usual; **When** that conversation needs a person, **Then** the guest receives the after-hours message, the escalation is recorded for the handoff team, and staff see it when working hours start.
10. **Given** an Invoice prefix "INV-" and next number 1001, **When** the admin reads the section, **Then** it shows both; a next number below 1 is refused.
11. **Given** a hotel with a monthly credit limit of 1,000, **When** its AI use reaches 800 credits in the billing period, **Then** the hotel's admins and the owner receive one "nearing the hotel's credit limit" notice for that period.
12. **Given** that hotel reaches 1,000 credits, **When** a guest writes in, **Then** the guest receives the cap holding message and is handed to staff with no AI call; due proactive messages are skipped with a reason naming the hotel's credit limit; the hotel's other AI features are refused as when credits run out; other hotels of the account are unaffected.
13. **Given** the owner raises that hotel's limit to 1,500, **When** the next guest message arrives, **Then** the concierge replies again.
14. **Given** the owner sets the account's low-balance alert levels to 50% and 90% used, **When** the period's usage crosses 50%, **Then** the existing credit notice is sent at 50%, and again at 90%, instead of today's fixed level.
15. **Given** automatic voucher email is on, **When** a reservation becomes confirmed and its primary guest has an email address, **Then** the voucher email is sent once, using the hotel's default template for the guest's language; **Given** it is off, **Then** no voucher email is sent on confirmation.

---

### User Story 3 - Choose which notices a hotel uses and when users get emails (Priority: P3)

A hotel admin turns off notice kinds the hotel does not want (for example "task completed")
and chooses, for each kind, whether email starts on or off for staff who have not chosen for
themselves. The account owner can set these as account defaults. Each user keeps their own
email choice per kind and can set quiet hours during which they receive no emails, while
in-app notices keep arriving. Each user also picks the language (English or Arabic) their
notices arrive in; the hotel sets the default for users who have not chosen.

**Why this priority**: Reduces notification noise per property and per person, building on the
notification system already in place.

**Independent Test**: Turn off "task completed" for a hotel: completing a task sends no notice
of that kind to anyone in that hotel, while other hotels still get it. Set a user's quiet hours
to 22:00–07:00: a non-urgent notice at 23:00 reaches their in-app inbox but sends no email; a
guest escalation at 23:00 is emailed.

**Acceptance Scenarios**:

1. **Given** a hotel that turned off a non-mandatory kind, **When** an event of that kind happens in that hotel, **Then** no one receives it on any channel.
2. **Given** a mandatory kind (billing, account access changes, support session), **When** an admin tries to turn it off or turn its email off, **Then** the request is refused.
3. **Given** a hotel default of email "off" for a kind and a user who never chose, **When** a notice of that kind is sent, **Then** it reaches the user in-app only; **Given** the user chose email "on", **Then** they also get the email.
4. **Given** a user's quiet hours of 22:00–07:00, **When** a non-urgent notice arrives at 23:00, **Then** it reaches the in-app inbox and no email is sent for it, neither then nor later.
5. **Given** the same quiet hours, **When** a mandatory notice, a guest escalation or a "daily AI message cap reached" notice arrives at 23:00, **Then** it is also emailed.
6. **Given** an employee without the Notifications section permission, **When** they change the hotel's notice settings, **Then** the request is refused with `403`; they can still change their own email choices and quiet hours.
7. **Given** a user who chose Arabic, **When** any staff notice is sent to them, **Then** its in-app text and email are in Arabic; **Given** a user who never chose in a hotel whose default is English, **Then** they get English.

---

### User Story 4 - Keep my account secure (Priority: P4)

A user changes their password while logged in, sees the devices where they are signed in
(device, last used, IP address) and signs out one of them or all others. They can turn on
two-factor login with an authenticator app and keep recovery codes. The account owner can
require two-factor for every admin of the account. A user is emailed when their account
signs in from a new device.

**Why this priority**: Valuable, but each item stands alone and none blocks the other sections.

**Independent Test**: Change the password with the correct current password, choosing to sign
out other sessions: other tokens stop working, the current one keeps working. Enable two-factor:
the next login asks for a code; a recovery code works once. Sign in from a new device: a login
alert email is sent.

**Acceptance Scenarios**:

1. **Given** a wrong current password, **When** the user changes their password, **Then** it is refused and the password is unchanged.
2. **Given** a correct current password and "sign out other sessions", **When** the change is saved, **Then** every other session of the user ends and the current one continues.
3. **Given** a user with three sessions, **When** they list sessions, **Then** each shows device, last used time, IP and whether it is the current one; **When** they revoke one, **Then** only that one stops working.
4. **Given** two-factor enabled, **When** the user logs in with the right password, **Then** they must also give a valid authenticator code or an unused recovery code before a session is issued; a used recovery code is refused the second time.
5. **Given** the owner requires two-factor for admins, **When** an admin, or the owner, without two-factor logs in, **Then** they can only enroll in two-factor (and log out) until enrolled.
6. **Given** a login from a device the user has not used before, **When** it succeeds, **Then** the user receives a login alert email naming the device, time and IP; a login from a known device sends none.
7. **Given** an impersonation session, **When** it tries to change the password, enroll or disable two-factor, list or revoke sessions, **Then** each is refused.

---

### Edge Cases

- A hotel moves to another account (existing super admin operation): its overrides stay; fields without an override follow the new account's defaults.
- An account default is cleared: hotels without an override fall back to the platform default for that field (for the cap, "no limit").
- A field override is set to the same value as the account default: it still counts as an override (source "hotel") until reset.
- The cap is reached in the middle of a multi-step guest reply: the reply in progress completes; the cap applies from the next message.
- The cap holding message is not an AI message and does not count toward the cap; with no holding message written, a platform default text in the guest's language (English or Arabic) is used.
- AI messages that fail to send do not count toward the cap; messages whose generation was refused for any reason (credits, subscription, cap) do not count.
- The hotel's timezone changes during the day: the cap's day follows the new timezone from that moment.
- A hotel turns off a notice kind that a user has set email "on" for: the hotel setting wins; the user's choice is kept for when the kind is turned back on.
- A hotel's credit limit is lowered below what it has already used this period: the limit applies from the next AI call.
- A hotel's credit limit is reached in the middle of a guest reply: the reply in progress completes, as for the daily cap.
- The account runs out of credits before a hotel reaches its limit: the existing out-of-credits behavior applies; the hotel limit never grants credits the account does not have.
- A reservation is confirmed, cancelled and confirmed again: the automatic voucher email is sent only for the first confirmation; staff can still send it again by hand.
- A reservation is created already confirmed (by import or WhatsApp): imports never send automatic voucher emails; other confirmed creations do.
- The guest's language has no default voucher template: the existing template fallback applies; with no usable template, no email is sent and the existing "voucher email failed" notice goes out.
- Quiet hours spanning midnight (22:00–07:00) and equal start and end (treated as no quiet hours).
- The handoff team is deleted: escalations fall back to the existing escalation recipients and the AI concierge section reports the team as missing.
- A user's last session is revoked from another device: that device's next request is unauthenticated.
- A user loses their authenticator and all recovery codes: an admin who may edit that user (owner for admins) can reset their two-factor; the reset is recorded in the event log.
- The owner requires two-factor while impersonation sessions are open: impersonation is unaffected (it never logs in with the user's password).
- A suspended or read-only (unpaid) account: settings remain readable; writes follow the existing subscription rule, except personal security actions (change password, revoke sessions, two-factor), which keep working.

## Requirements *(mandatory)*

### Functional Requirements

**Structure and inheritance (P1)**

- **FR-001**: The system MUST offer one Settings area grouped into sections at three levels: account, hotel and personal.
- **FR-002**: Account settings MUST be editable by the account owner only; admins of the account MUST be able to read them; employees MUST NOT.
- **FR-003**: Each inheritable hotel field MUST be returned with its effective value and its source (`account`, `hotel`, or `default` when neither sets it).
- **FR-004**: A hotel MUST be able to override any inheritable field and reset it so it follows the account again.
- **FR-005a**: A hotel's currency and timezone MUST be the hotel's own values, not inherited: the account's default currency and timezone MUST only pre-fill them when a hotel is created, and changing the account values MUST NOT change any existing hotel.
- **FR-005**: Changing an account default MUST change the effective value of every hotel of the account that has no override for that field, and no other hotel.
- **FR-006**: The existing hotel settings (branding, proactive messaging, guest memories on/off, housekeeping and maintenance defaults, inspection required) MUST be read and changed through the Settings area with the same validation and effects they have today. The free-form AI preferences value is replaced by the AI concierge persona fields (FR-011) and is not kept.
- **FR-007**: The existing hotel record endpoint MUST stop accepting the moved settings fields, and the change MUST be documented as a breaking change. There is no production data yet, so no transition period is needed.
- **FR-008**: Each hotel section MUST have its own view and update permissions; an employee without a staff role MUST get none of them; admins hold all of them.
- **FR-009**: Every settings change at any level MUST be recorded in the event log with the actor, level, section, changed fields and old and new values; secret values (none in scope today) MUST be recorded as changed without their values.
- **FR-010**: A user MUST NOT be able to read or change another hotel's or another account's settings.

**AI concierge (P2)**

- **FR-011**: The AI concierge section MUST hold: assistant name, tone (formal or friendly), greeting (used in the concierge's first reply of a conversation's local day), sign-off and reply languages (from the supported languages English and Arabic); working hours and an after-hours message; the handoff team; the cap holding message.
- **FR-012**: The concierge MUST use the persona and tone settings in every guest reply, and reply in the guest's language when it is among the reply languages, otherwise in the hotel's first reply language.
- **FR-013**: The concierge MUST reply to guests at all hours; working hours MUST NOT stop or limit its replies (only the daily AI message cap does, FR-015–FR-019). Working hours describe when staff are available: when a conversation is handed to staff outside working hours, the guest MUST receive the after-hours message and the escalation MUST be recorded for the handoff team as usual. With no working hours set, staff are treated as always available.
- **FR-014**: Proactive messaging settings MUST be edited in this section with the same fields, limits and meaning as today, including the per-guest daily cap of 1–3.
- **FR-015**: The section MUST hold a hotel-wide daily AI message cap: a whole number of at least 1, or empty for no limit; empty by default; inheritable from the account.
- **FR-016**: The cap MUST count every AI message the concierge sends to guests of the hotel, where one AI reply or one proactive message counts as 1 however many WhatsApp messages it is split into, between local midnight and the next local midnight in the hotel's timezone. Messages not generated MUST NOT count; a generated reply counts even if its delivery fails, because its credits are already spent.
- **FR-017**: When the count reaches 80% of the cap (rounded up), the system MUST send the hotel's admins and the owner one "nearing the daily AI message cap" notice per hotel per day.
- **FR-018**: When the cap is reached, the system MUST defer due proactive messages to the next local day with a skip reason distinct from the per-guest cap, and these MUST appear in the existing daily summary of skipped proactive messages.
- **FR-019**: When the cap is reached, an inbound guest message MUST NOT trigger an AI call or debit credits; the guest MUST receive the hotel's cap holding message, sent without AI, once per conversation per local day (later messages that day get no automatic reply); the conversation MUST be escalated to staff as a request for a person; and the hotel's admins and the owner MUST receive one "daily AI message cap reached" notice per hotel per day.
- **FR-020**: The two new notices MUST be notice kinds of the existing notification system with English and Arabic texts and both channels; their recipients MUST be the hotel's admins and the account owner only, and no staff role permission MUST add other recipients; "cap reached" MUST pass quiet hours (FR-033).
- **FR-021**: The hotel's AI concierge settings section MUST show today's AI message count against the cap.

**Invoice (P2)**

- **FR-022**: The Invoice section MUST hold: number prefix, next number, legal name, tax ID, footer text and logo; all except the next number are inheritable from the account.
- **FR-023**: The next number MUST be a whole number of at least 1. Nothing issues invoice numbers in this feature, so no check against issued numbers applies yet.
- **FR-024**: The Invoice settings MUST be stored and returned only. No existing document or ledger calculation changes in this feature; documents adopt them in a later spec.

**Credit budget (P2)**

- **FR-044**: The account owner MUST be able to set, per hotel, an optional monthly credit limit (a whole number of credits, or empty for no limit; empty by default). Admins MUST be able to read the limit and usage of the hotels they reach, and no others.
- **FR-045**: A hotel's usage MUST be the credits debited for that hotel's AI use in the account's current billing period, and MUST reset when the period changes.
- **FR-046**: At 80% of a hotel's limit, the hotel's admins and the owner MUST receive one "nearing the hotel's credit limit" notice per hotel per period.
- **FR-047**: At the limit, the hotel's AI MUST stop as follows until the limit is raised or the period changes: guest messages get the cap holding message and are escalated with no AI call (as FR-019); due proactive messages are skipped with a reason naming the hotel's credit limit; the hotel's other AI features are refused the same way as when the account has no credits, including knowledge indexing, which fails as blocked by billing with the existing "knowledge document blocked" notice. Other hotels MUST be unaffected. The hotel's admins and the owner MUST receive one "hotel credit limit reached" notice per hotel per period.
- **FR-048**: The owner MUST be able to set the account's low-balance alert levels (one to three percentages of the period's credits used); the existing credit notice MUST be sent once per level per period at those levels instead of today's fixed level. With none set, today's levels apply.
- **FR-049**: The two new credit notices MUST be notice kinds of the existing notification system with English and Arabic texts and both channels; "hotel credit limit reached" MUST pass quiet hours.

**Vouchers (P2)**

- **FR-050**: The hotel Vouchers section MUST hold whether the voucher email is sent automatically to the primary guest when a reservation becomes confirmed (off by default), and MUST show and change the hotel's default voucher template for each language, the same default the voucher templates screen uses today.
- **FR-051**: With automatic voucher email on, the system MUST send the voucher email once per reservation, on its first confirmation, when the primary guest has an email address, through the existing voucher email flow and its limits. Reservations created by import MUST NOT trigger it.

**Notifications (P3)**

- **FR-025**: The hotel Notifications section MUST let an authorized user turn each non-mandatory notice kind off for the hotel, and set each kind's default email on/off for users who have not chosen.
- **FR-026**: Mandatory notice kinds MUST NOT be turned off, nor their email turned off, at any level.
- **FR-027**: These settings MUST be inheritable from the account.
- **FR-028**: A notice kind turned off for a hotel MUST NOT be delivered to anyone for events of that hotel, on any channel; this MUST be enforced where recipients and channels are decided, so no individual notice needs its own check.
- **FR-029**: A user's own email choice for a kind MUST take precedence over the hotel's default, but never over a kind being turned off for the hotel.
- **FR-030**: The channels remain in-app and email; who receives each notice and the timing of existing notices are unchanged.
- **FR-031**: Each user MUST be able to set quiet hours (start and end time) in their personal Notifications section.
- **FR-032**: Quiet hours MUST be read in the timezone of the hotel the notice belongs to; for notices with no hotel (account billing) in the user's home hotel's timezone.
- **FR-033**: During quiet hours no email MUST be sent for a notice, and it MUST NOT be sent later; mandatory notices, guest escalations and "daily AI message cap reached" MUST be emailed anyway. In-app delivery MUST NOT be affected.

- **FR-052**: Each user MUST be able to choose English or Arabic as their language in their personal settings; the hotel MUST hold a default language for users who have not chosen (English by default).
- **FR-053**: Every staff notice, in-app and email, MUST be written in the recipient's language; a user's chosen language MUST be returned with their profile so the frontend can use it.

**Security (P4)**

- **FR-034**: A user MUST be able to change their password by giving their current password and a new one that meets the existing password rules, with an option to end their other sessions.
- **FR-035**: A user MUST be able to list their own sessions (device, last used time, IP, current or not) and end one session or all sessions except the current one.
- **FR-036**: A user MUST be able to enroll in two-factor login with an authenticator app (time-based codes), receive single-use recovery codes, regenerate them and turn two-factor off with their password.
- **FR-037**: With two-factor on, login MUST require a valid code or an unused recovery code before a session is issued.
- **FR-038**: The account owner MUST be able to require two-factor for every admin of the account, the owner included; employees are never required to enroll. An admin (or the owner) without two-factor MUST be limited to enrolling and logging out until enrolled.
- **FR-039**: A user who may edit another user (the owner for admins, an admin for employees) MUST be able to reset that user's two-factor; this MUST be recorded in the event log and the user notified.
- **FR-040**: A login from a device not seen before for that user MUST send the user a login alert email with device, time and IP; this notice MUST be mandatory.
- **FR-041**: Changing the password, any two-factor change, and listing or ending sessions MUST be refused during an impersonation session, before any other check.
- **FR-042**: Personal security actions MUST keep working for accounts whose subscription is read-only.
- **FR-043**: Login attempts with two-factor codes MUST be rate-limited like password login.

### Key Entities

- **Account settings**: one per account; holds the defaults for each inheritable section field.
- **Hotel settings**: one per hotel; holds the hotel's overrides and its hotel-only fields; reading it combines overrides, account defaults and platform defaults into effective values with sources.
- **Settings section**: a named group of fields with its level(s), which fields are inheritable, and its view and update permissions.
- **Daily AI message count**: per hotel per local day, the number of AI replies and proactive messages sent, plus whether the "nearing" and "reached" notices went out.
- **Notice kind setting**: per account or hotel and per notice kind: on/off and default email.
- **Personal notification settings**: per user: email choice per kind (existing), quiet hours and language.
- **Hotel credit limit**: per hotel: the optional monthly limit, the period's usage, and whether the "nearing" and "reached" notices went out this period.
- **Credit alert levels**: per account: the chosen percentages, replacing today's fixed level.
- **Two-factor enrollment**: per user: the authenticator secret (stored protected), recovery codes (stored so they cannot be read back), enabled time.
- **Known device**: per user: the devices that have logged in successfully, used to decide whether to send a login alert.
- **Session**: a user's sign-in token, with device, last used time and IP.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: An owner can set a default once and see it in effect on every non-overriding hotel of the account in a single step, with no per-hotel edit.
- **SC-002**: Every hotel setting a user can change is reachable from the one Settings area; no hotel setting remains editable only from another screen.
- **SC-003**: With a cap set, a hotel's AI concierge sends at most the cap's number of AI messages per local day (plus at most the replies already in progress when the cap is reached) in 100% of tested days, and no credits are spent on guest messages after the cap.
- **SC-004**: Staff learn of the cap before it stops the AI: the "nearing" notice arrives before the last 20% of the day's messages are used, in every tested case.
- **SC-005**: A notice kind turned off for a hotel produces zero deliveries in that hotel, and zero emails reach a user in their quiet hours except the allowed urgent kinds.
- **SC-006**: A user can change their password, or sign out a lost device, in under one minute without contacting an admin.
- **SC-007**: Every settings change can be traced to who made it and what changed, from the event log alone.
- **SC-008**: No user can read or change another hotel's settings, and no employee can change a section their staff role does not grant, in the isolation and permission test suites.
- **SC-009**: With a hotel credit limit set, that hotel never uses more than its limit (plus at most one AI reply in progress) in a billing period, and other hotels of the account keep working, in every tested case.
- **SC-010**: A staff member who chose Arabic receives 100% of their notices in Arabic.

## Assumptions

- No production data exists yet (development stage); moved fields can be moved without a data backfill plan, and the frontend follows from a changes document.
- The platform default for every inheritable field is today's behavior (for example proactive messaging off, guest memories as today, no daily AI cap).
- The hotel's own timezone and currency remain fields of the hotel, edited in the General section; the account's existing default currency and default timezone are edited in the account's General section.
- Hotel policy (the existing hotel policy screen) is not part of this feature; it can be linked from Settings by the frontend.
- "AI messages" for the cap are messages the guest concierge sends to guests; the admin advisor, insights and recommendations generation are not counted (they remain governed by credits and the existing spend ceiling).
- The cap counts messages, not credits; the existing credit balance and spend ceiling stay the final guard.
- Escalation on reaching the cap reuses the existing "guest needs a person" escalation and its notice.
- Personal timezone and date-format preferences are out of scope; quiet hours use hotel timezones (FR-032). Language covers staff notices only; the guest's language keeps following the guest's own preference.
- Two-factor uses standard time-based authenticator apps; SMS codes are out of scope.
- A "device" is identified by the client's user agent plus a client-supplied device name where available; IP is shown as recorded at last use.
- When to hand a guest to staff stays the AI's own judgment, as today; hotels cannot configure escalation rules or topics.
- Out of scope: pitching rules per hotel, guest data retention, account profile, hotel opt-out keywords, tax rates, service charge, payment methods, AI guardrails, front desk rules, WhatsApp or web push staff channels, recipient routing, digest emails.
