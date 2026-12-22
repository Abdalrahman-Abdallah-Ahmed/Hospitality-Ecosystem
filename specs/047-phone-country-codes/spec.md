# Feature Specification: Country Codes on All Phone Numbers

**Feature Branch**: `047-phone-country-codes`

**Created**: 2026-12-22

**Status**: Draft

**Input**: User description: "for the guests module i found an issue that makes the incoming whatsapp message of the guest get ignored. for example when the phone number of the guest is saved like 01121212122 and the incoming message number is prefixed with 2 'the country key' the message get ignored. need to enforce saving the country code of all phone numbers accross the system to not fall in this issue again"

## Overview

WhatsApp always sends a guest's number with its country code (`201121212122`). Staff often
type it the local way (`01121212122`), and the system saves it as typed. The two do not
match, so the guest is treated as a stranger and their message is ignored without anyone
being told. Messages the hotel sends to that guest also go to an incomplete number.

Today only the reservation import adds a missing country code. This feature applies one rule
everywhere a phone number is saved: **it is saved with its country code, or it is not saved.**

**Terms**:

- *Full number*: a valid phone number with its country code, such as `+201121212122`.
- *Local number*: a number written without its country code, such as `01121212122`.
- *Hotel's country*: the country set on the hotel, or on its account when the hotel has none.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - A guest saved with a local number is recognised on WhatsApp (Priority: P1)

A receptionist at an Egyptian hotel adds a guest and types `01121212122`. The system saves
`+201121212122`. When the guest writes on WhatsApp, they are recognised and answered.

**Why this priority**: This is the reported problem. The guest gets no answer and the hotel
does not know they wrote.

**Independent Test**: At a hotel whose country is Egypt, create a guest with `01121212122`,
send an inbound WhatsApp message from `201121212122`, and confirm the guest is recognised
and gets a reply.

**Acceptance Scenarios**:

1. **Given** a hotel in Egypt, **When** staff save a guest with `01121212122`, **Then** the
   saved and displayed number is `+201121212122`.
2. **Given** that guest, **When** a WhatsApp message arrives from `201121212122`, **Then** it
   is handled as that guest's message and is not ignored.
3. **Given** a hotel in Egypt, **When** staff save `+20 112 121 2122`, `0020 112 121 2122`,
   `201121212122` or `٠١١٢١٢١٢١٢٢`, **Then** each is saved as `+201121212122`.
4. **Given** a hotel in Egypt, **When** staff save a foreign guest as `+49 1512 3456789`,
   **Then** the German number is kept and Egypt's code is not added.
5. **Given** an existing guest, **When** staff change the phone to a local number, **Then**
   the same rule applies as on creation.

---

### User Story 2 - A number that cannot be completed is refused with a clear reason (Priority: P1)

When the system cannot tell the full number, it refuses to save it and says what to type.

**Why this priority**: Saving an incomplete number is what makes the failure silent. The rule
only holds if there is no way around it.

**Independent Test**: Try to save a guest with a mistyped number, and with a local number at a
hotel with no country. Both are refused with a message on the phone field.

**Acceptance Scenarios**:

1. **Given** a hotel in Egypt, **When** staff save a guest with `0112121` (too short),
   **Then** nothing is saved, and the message says the number is not valid and to start it
   with `+` and the country code if it is from another country.
2. **Given** a hotel and an account with no country set, **When** staff save `01121212122`,
   **Then** nothing is saved, and the message asks for the number with its country code.
3. **Given** the same hotel, **When** staff save `+201121212122`, **Then** it is saved.
4. **Given** staff leave an optional phone field empty, **When** they save, **Then** it is
   saved with no phone, as today.

---

### User Story 3 - The rule holds everywhere a phone number enters the system (Priority: P2)

The same rule applies to guests added on a reservation, guests added by the Admin AI,
imported guests, staff users, and the hotel's own contact number.

**Why this priority**: One entry point without the rule brings the problem back. Staff users
matter too: an admin who is recognised by their profile number is ignored in the same way.

**Independent Test**: Enter the same local number through each entry point and confirm every
saved record holds the same full number.

**Acceptance Scenarios**:

1. **Given** a hotel in Egypt, **When** staff create or edit a reservation with a guest whose
   phone is `01121212122`, **Then** the guest is saved with `+201121212122`.
2. **Given** a hotel in Egypt, **When** an admin asks the Admin AI to add a guest or a
   reservation with `01121212122`, **Then** the full number is saved, and the AI's answer
   shows it.
3. **Given** the Admin AI is given a number that cannot be completed, **When** it tries to
   save, **Then** nothing is saved and it asks the admin for the full number.
4. **Given** an import file with a number that cannot be completed, **When** it is imported,
   **Then** the guest is imported without a phone and the report has a warning that names the
   row and the reason. If the guest then has no phone, email or guest id, the row fails as it
   does today.
5. **Given** a user of a hotel in Egypt, **When** their profile phone is saved as
   `01121212122`, **Then** it is saved as `+201121212122`, and it is refused if another user
   already has that number in any written form.
6. **Given** a hotel in Egypt, **When** its contact phone is saved as `0221234567`, **Then**
   it is saved as `+20221234567`.

---

### User Story 4 - The same number is the same person, however it is typed (Priority: P2)

Staff who type a local number still find the guest, and do not create a second record.

**Why this priority**: Staff will keep typing local numbers. If only the saved form changed,
searches would stop finding guests and duplicates would appear.

**Independent Test**: Save a guest with `+201121212122`, then search for `01121212122` and try
to add a new guest with it. The search finds the guest and no second record is created.

**Acceptance Scenarios**:

1. **Given** a guest saved with `+201121212122` at a hotel in Egypt, **When** staff add a
   guest with `01121212122`, **Then** the existing guest is returned and no new one is made.
2. **Given** that guest, **When** staff search guests, stays or users for `01121212122`,
   `+201121212122` or `201121212122`, **Then** the matching record is found each time.
3. **Given** that guest, **When** an admin asks the Admin AI about the guest with
   `01121212122`, **Then** the AI finds them.
4. **Given** another hotel has a guest with the same number, **When** staff search or add the
   guest at this hotel, **Then** the other hotel's guest is never shown, matched or changed.

### Edge Cases

- **Foreign number typed without `+` or `00`**: it is read as a number of the hotel's
  country. If it is not valid there, it is refused; the system does not guess another country.
- **A foreign local number that is also valid in the hotel's country**: it is completed with
  the hotel's country, because nothing shows it is foreign. The saved number is displayed in
  full so staff can notice.
- **Countries whose local numbers do not drop the first 0** (such as Italy): the number is
  completed by that country's own rules, not by swapping a leading 0.
- **A full number without `+` at a hotel with no country**, such as `201121212122`: refused, and
  dropped with a warning by the import, because nothing shows which country it belongs to.
  Setting the hotel's country fixes it.
- **The hotel's country changes later**: numbers already saved do not change.
- **A record that already holds an incomplete number**: editing other fields still works. The
  number is completed on that save if possible, and otherwise left as it is.
- **A hotel hotline** (a short number such as `16123`): accepted as typed for the hotel's
  contact phone only, because short numbers have no country code.
- **Two forms of one number in the same request**, such as two guests on one reservation:
  treated as the same number.
- **A user with no hotel**, such as a super admin: there is no country to use, so the full
  number is required.

## Requirements *(mandatory)*

### Functional Requirements

**Saving**

- **FR-001**: Every phone number saved for a guest, a user or a hotel MUST be a valid full
  number, whichever way it enters the system. The only exception is FR-008.
- **FR-002**: A local number MUST be completed with the hotel's country, following that
  country's own numbering rules.
- **FR-003**: A number starting with `+` or `00` MUST be read as already having a country
  code, whatever the hotel's country is.
- **FR-004**: Spaces, dashes, brackets and Arabic digits MUST be accepted and MUST NOT affect
  the saved number.
- **FR-005**: A number that cannot be read as a valid full number MUST be refused with an
  error on that field, and nothing in the request may be saved. The error MUST say how to fix
  it, and MUST tell apart "not a valid number" from "country code missing and the hotel has no
  country". It MUST be shown in English or Arabic: in the signed-in user's language, or in the
  browser's language at sign-up.
- **FR-006**: Saved numbers MUST be returned and displayed in one form: `+`, country code,
  number, with no spaces.
- **FR-007**: The rule MUST apply to guests (own screen, reservation guest lists, Admin AI,
  import), users (hotel and super admin screens, sign-up where a phone is given), and hotels
  (sign-up, hotel settings, super admin screens).
- **FR-008**: A hotel's contact phone MAY be a short number of 3 to 6 digits, saved as typed.
- **FR-009**: Saving a record without changing its phone number MUST NOT fail because of that
  number. If the unchanged number is incomplete and can be completed, it MUST be completed,
  unless another user already has the full number; then it stays as it is.
- **FR-010**: Empty optional phone fields MUST stay allowed.

**Import**

- **FR-011**: The import MUST NOT save a number it cannot complete. It MUST import the guest
  without a phone and warn in the preview and report, naming the row and the reason. This
  replaces today's behaviour of keeping the number as written.

**Matching and finding**

- **FR-012**: An inbound WhatsApp message MUST be matched to the guest or admin holding that
  full number.
- **FR-013**: Duplicate checks, for guests within a hotel and for users across the system,
  MUST compare full numbers.
- **FR-014**: Searching by a complete phone number MUST find the record whether the number is
  typed locally or in full, in lists and through the Admin AI. Searching by part of a number
  MUST keep working as it does today.
- **FR-015**: The WhatsApp pairing status check MUST accept a local number in the same way.
- **FR-016**: Matching MUST stay exact on the full number. The system MUST NOT match on the
  last digits or on similar numbers, so one guest's message is never attached to another.
- **FR-017**: Messages from numbers that belong to nobody MUST still be ignored, as today.
- **FR-018**: All matching and searching MUST keep today's separation between hotels.

### Key Entities

- **Guest**: the phone number is their identity on WhatsApp and one of the ways duplicates
  are found.
- **User**: a staff member; the profile phone is unique across the system and can identify an
  admin on WhatsApp.
- **Hotel**: supplies the country for local numbers, and has its own contact phone.
- **Account**: supplies the country when the hotel has none.
- **Paired WhatsApp device**: holds the number WhatsApp sent, which already has its country
  code. It does not change.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: 100% of guests saved with a valid local number at a hotel with a country are
  recognised when they write on WhatsApp.
- **SC-002**: After this feature, no entry point can save a new guest, user or hotel phone
  number without a country code, except hotel short numbers.
- **SC-003**: Entering one number in each accepted written form gives one identical saved
  number and one guest record.
- **SC-004**: Every refused number comes with a message that tells the person what to type.
- **SC-005**: Searching for a saved guest by local or full number finds them every time.
- **SC-006**: No message is attached to a guest whose full number differs from the sender's.

## Assumptions

- **Completing is preferred to refusing.** Staff keep typing local numbers; the system adds
  the country code when the hotel's country makes it certain enough.
- **No clean-up of existing records.** The system has test data only, so saved numbers are
  not converted in bulk. An existing test guest with a local number is recognised only after
  staff open and save them again, or the database is reseeded. Until then, adding the same
  person again creates a second guest, because the old number does not match the full one.
  This is accepted for test data; reseeding avoids it.
- **The hotel's country stays optional.** A hotel without one can still save full numbers.
- **The frontend changes separately**, following a handoff document. It needs to show the new
  errors and the number as saved. A country picker on phone fields is not required.
- API documentation is updated, and the change in accepted phone numbers is listed as a
  breaking change.

## Out of Scope

- Checking that a number is really on WhatsApp or belongs to the guest.
- Merging guests who are already duplicated.
- Alerting staff about messages from unknown numbers.
- Countries where WhatsApp itself sends a slightly different number from the official one
  (known for some Mexican, Argentinian and Brazilian mobiles). Those guests can still be
  missed after this feature.
- The hotel phone typed for a single voucher, which is printed text and is not saved as a
  contact number.
