# Feature Specification: Registration Setup Flow with Property Presets

**Feature Branch**: `033-registration-setup-presets`

**Created**: 2026-11-27

**Status**: Draft

**Input**: User description: "Convert the registration page into a multi-step registration flow. Each step gathers information that helps configure the hotel. Today a new account is empty: no rooms for reservations, no room types for rooms, no teams and no task categories. Create presets for a few property types; questions asked during registration pick the preset to apply."

## Clarifications

### Session 2026-11-27

- Q: Which property types get a preset? → A: Five: Small hotel / B&B, City / business hotel, Resort, Hostel, Serviced apartments. A sixth, Camp, was added later (next answer).
- Q: Do camps get their own preset? → A: Yes. Camp, for beach and desert camps like those in Nuweiba: huts with shared bathrooms, chalets, Bedouin tents, and activities such as snorkelling, desert safaris and Bedouin evenings.
- Q: Does setup create the actual rooms (room numbers)? → A: ~~No, room types only.~~ Revised: the wizard asks whether to add rooms now. If the owner says yes, they enter how many rooms of each selected room type, and the rooms are created with the preset. If they say no, only room types are created.
- Q: How are the rooms numbered? → A: The wizard asks whether to number them automatically or in a chosen format. The formats are Simple sequence, By floor, Room-type prefix and Building / block, each with settings that have defaults. Each preset suggests one format.
- Q: How long may the wizard be? → A: Short and not boring: at most 4 screens after the account step, one-tap choices, everything pre-filled, details hidden behind "Customize" / "Change". The earlier six detection questions are cut to property type, plus size and facilities for hotels only; the four room questions are merged into one screen.
- Q: How is the preset chosen? → A: The answers to the setup questions pick a recommended preset. The owner sees what it contains and can switch to another preset or leave items out before applying it.
- Q: How does the flow run? → A: Account first, setup wizard after. The first step creates the account and signs the owner in; the remaining steps are an onboarding wizard that can be finished now or later.
- Q: What does a preset create? → A: Room types, teams, task categories (each linked to its team), staff roles, and activity categories, plus rooms when the owner asks for them. It does not create activities. (Housekeeping and maintenance settings: see the clarification below.)
- Q: Should applying a preset also fill in the hotel's housekeeping and maintenance settings? → A: Yes, automatically from the preset: housekeeping team, cleaning and inspection task categories, maintenance team and maintenance task category. A setting whose item was unticked stays empty.
- Q: In the Hostel preset, how is a dorm set up? → A: Each bed is a room. Dorm room types hold 1 guest, the owner enters the number of beds, and each bed becomes its own room, so beds are booked one at a time with no change to reservations.
- Q: Can an owner undo a wrong preset? → A: Yes, until first use. Undo removes exactly what the preset created and returns the hotel to "not completed", as long as there are no reservations, tasks or activity bookings, and no employee holds a preset staff role.
- Q: Can the owner set room prices in the wizard? → A: Yes, an optional "price per night" field per room type on the rooms screen, in the hotel's currency. Blank means 0, and the summary reminds the owner about any type still at 0.
- Q: Can an owner stop the "setup not completed" reminder without applying a preset? → A: Yes, with an "I'll set up myself" action. The hotel is marked dismissed: no more reminders, but the wizard stays reachable from hotel settings and can still be applied once.
- Q: (Planning) How do presets relate to the default Housekeeping and Maintenance teams every hotel already gets? → A: They build on them. The presets use the default team and category names (no "Operations" team, no "Repair" category). Defaults show as "already set up", are reused by name, and are never removed by undo.
- Q: What language are preset items named in? → A: English only. Owners rename items afterwards if they want another language.
- Q: Who runs the wizard, and how often? → A: Only the account owner, once per hotel. A hotel that has had a preset applied is not offered the wizard again, unless the owner undoes the setup (see below). Skipping leaves the hotel with only its default teams, as today, and the owner can return to the wizard later.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Apply a preset and start working (Priority: P1)

A new owner finishes the account step and lands in the setup wizard. They tap their property type (and, for a hotel, its size), see the recommended preset and what it contains, and apply it. The hotel now has room types, teams, task categories, staff roles and activity categories that fit the property. The owner can then add rooms straight away, without first building room types, and create tasks that go to a team.

**Why this priority**: This removes the "empty account" problem, which is the main source of friction after registration.

**Independent Test**: Register a new account, answer the questions for any property type, apply the recommended preset, then create a room under one of the new room types and a task in one of the new task categories, with no other setup.

**Acceptance Scenarios**:

1. **Given** an owner who has just registered, **When** they answer the setup questions and apply the recommended preset, **Then** the hotel holds every room type, team, task category, staff role and activity category listed for that preset in the Preset Catalog.
2. **Given** a preset has been applied, **When** the owner opens the "add room" screen, **Then** the preset's room types are available to choose.
3. **Given** a preset has been applied, **When** the owner creates a task, **Then** the preset's task categories are available, and each one is already linked to its team.
4. **Given** a preset has been applied, **When** the owner assigns a staff role to a new employee, **Then** the preset's roles are available, and each grants only the permissions listed for it.
5. **Given** the preset has been applied, **When** the wizard finishes, **Then** it shows a summary of what was created and the next steps: set prices for any room type still at 0, and add rooms if none were created.
6. **Given** a preset has been applied, **When** a guest checks out, **Then** housekeeping creates its cleaning task in the preset's Cleaning category, assigned to the housekeeping team, with no settings change first.

---

### User Story 1b - Add rooms during setup (Priority: P1)

The last screen lists the kept room types with +/− steppers. The owner sets how many rooms they have of each and taps "Finish setup", or taps "I'll add rooms later". Numbering is Automatic unless the owner switches it to Custom and picks a format. Applying then also creates the rooms, so the owner can take a reservation immediately.

**Why this priority**: Without rooms, a reservation cannot be created. This closes the first gap the owner hits after registration.

**Independent Test**: Register, choose any preset, set 3 Doubles and 2 Twins on the rooms screen, finish, then create a reservation for one of the new rooms with no other setup.

**Acceptance Scenarios**:

1. **Given** the owner sets a count for each kept room type, **When** they tap "Finish setup", **Then** the hotel holds exactly that many rooms of each type, all available and clean.
2. **Given** the owner chose Automatic numbering, **When** rooms are created, **Then** the numbers run in sequence from 101, grouped by room type in the order the preset lists them. For example, 3 Doubles and 2 Twins become 101–103 (Double) and 104–105 (Twin).
3. **Given** the owner taps "I'll add rooms later", **When** the preset is applied, **Then** no rooms are created, and the summary directs them to add rooms.
4. **Given** the owner unticked a room type on screen 3, **When** they reach the rooms screen, **Then** that room type is not listed.
5. **Given** the owner enters 0 for a room type, **When** they apply, **Then** the room type is created with no rooms.
6. **Given** the owner chose "By floor" with 2 rooms per floor, starting at floor 1, **When** 3 Doubles and 2 Twins are created, **Then** the numbers are 101, 102, 201 (Double) and 202, 301 (Twin), and each room records its floor.
7. **Given** the owner chose "Room-type prefix" with codes DBL and TWN, **When** 3 Doubles and 2 Twins are created, **Then** the numbers are DBL-01 to DBL-03 and TWN-01 to TWN-02.
8. **Given** the owner changes a count, the format, or a setting, **When** the rooms screen updates, **Then** they see the first and last room number for each room type, before anything is created.
9. **Given** the owner types 120 as the Double's price and leaves the Twin's blank, **When** they finish, **Then** the Double room type costs 120 per night, the Twin costs 0, and the summary asks them to price the Twin.

---

### User Story 2 - Review and adjust the recommendation (Priority: P2)

Before applying, the owner sees which preset was recommended and why, and every item it would create. They can switch to any other preset, and they can leave out individual items they don't want (for example the "Spa & wellness" activity category).

**Why this priority**: The questions cannot fit every property perfectly. Letting the owner correct the result avoids unwanted records they would otherwise delete by hand.

**Independent Test**: Pick Hotel with 21–80 rooms so that "City / business hotel" is recommended, switch to "Resort", untick two items, apply, and check that the hotel holds the Resort items minus the two that were unticked.

**Acceptance Scenarios**:

1. **Given** the recommendation screen, **When** the owner switches to another preset, **Then** that preset's full contents are shown instead, with every item ticked.
2. **Given** the owner unticks items, **When** they apply the preset, **Then** none of the unticked items are created.
3. **Given** the owner unticks a team, **When** they look at the task categories linked to that team, **Then** those task categories are unticked too, with a note that they depend on the team. The owner cannot tick them again while the team stays unticked.

---

### User Story 3 - Skip setup now, finish later (Priority: P3)

An owner who wants to look around first can skip the wizard at any step. The hotel keeps only the default Housekeeping and Maintenance teams and categories, as today. Until a preset is applied, the owner is reminded that setup is unfinished and can reopen the wizard and pick up from the questions.

**Why this priority**: Registration must not become a barrier. Skipping keeps today's behaviour available.

**Independent Test**: Register, skip the wizard, confirm the hotel has only its default teams and is still marked as "setup not completed", reopen the wizard, and apply a preset.

**Acceptance Scenarios**:

1. **Given** an owner who skipped the wizard, **When** they sign in again, **Then** the hotel is reported as "setup not completed" and the wizard can be opened.
2. **Given** a hotel that has had a preset applied, **When** anyone tries to open or apply the wizard for it, **Then** the request is refused and the hotel is reported as "setup completed".
3. **Given** an admin who is not the account owner, or an employee, **When** they try to open or apply the wizard, **Then** they are refused.
4. **Given** an owner who chose "I'll set up myself", **When** they sign in again, **Then** no reminder is shown, the hotel reports "not completed, reminder dismissed", and the wizard can still be opened from hotel settings and applied.
5. **Given** a hotel whose reminder was dismissed, **When** the owner later applies a preset, **Then** the hotel reports "completed" like any other set-up hotel.

---

### User Story 4 - Set up a hotel added to an existing account (Priority: P3)

When an owner adds another hotel to their account, that hotel also starts with "setup not completed", and the owner can run the wizard for it on its own.

**Why this priority**: The rule is "once per hotel", so multi-hotel accounts get the same help without extra design work.

**Independent Test**: Add a second hotel to an account whose first hotel already has a preset, run the wizard for the second hotel, and check that the first hotel is unchanged.

**Acceptance Scenarios**:

1. **Given** an account with one set-up hotel, **When** the owner adds a second hotel, **Then** the second hotel reports "setup not completed".
2. **Given** a preset applied to the second hotel, **When** the owner views the first hotel's records, **Then** nothing in the first hotel has changed.

---

### User Story 5 - Undo a wrong setup (Priority: P3)

An owner who picked the wrong preset can undo the setup while nothing depends on it yet. Undo removes exactly what the preset created and puts the hotel back to "setup not completed", so the wizard can run again.

**Why this priority**: Setup is once per hotel. Without undo, a wrong tap on screen 1 means deleting dozens of records by hand.

**Independent Test**: Apply the Resort preset with rooms, undo it, and check that the hotel is empty again and reports "setup not completed". Then apply Small hotel / B&B.

**Acceptance Scenarios**:

1. **Given** a preset was applied and nothing it created has been used, **When** the owner undoes the setup, **Then** every record the preset created is removed, any setting the preset filled in is emptied, and the hotel reports "setup not completed".
2. **Given** a preset was applied, **When** a reservation, a task or an activity booking exists in the hotel (even one that was later deleted), or an employee holds a preset-created staff role or belongs to a preset-created team, **Then** undo is refused, and the message names what blocks it.
3. **Given** an item was skipped at apply time because a record of that name already existed, **When** they undo the setup, **Then** that existing record is kept.
4. **Given** the owner renamed or edited a preset-created record, **When** they undo the setup, **Then** that record is still removed. Undo works by what the preset created, not by name.
5. **Given** the setup was undone, **When** the owner checks whether undo is still offered, **Then** the hotel reports whether undo is available, and why not when it isn't.

---

### Edge Cases

- **Owner already created records before running the wizard**: an item whose name matches an existing record of the same kind in that hotel (ignoring case) is skipped, not duplicated and not overwritten. The summary lists skipped items.
- **Applying twice at once** (double click, two tabs): exactly one apply succeeds. The other is refused as "setup already completed", and no duplicates are created.
- **Failure partway through applying**: nothing is created. The hotel stays "setup not completed", and the owner can retry.
- **Room number already taken** (the owner added rooms by hand before running the wizard): numbering skips any number already used in the hotel and carries on with the next free one. Existing rooms are never changed.
- **More rooms than the floors or blocks hold**: by floor, floors past 99 are refused (rooms per floor × floors must fit); by block, blocks past Z are refused. The owner is asked to raise rooms per floor or rooms per block.
- **Prefix codes that clash**: two room types cannot share a prefix code. The wizard flags the clash before the preview.
- **Preview goes stale** (another admin adds a room with a previewed number before the owner applies): applying skips that number, and the result shows the numbers actually used.
- **Room count too large**: each room type accepts 0–500 rooms, and the total is capped at 1,000 per apply. A higher count is rejected with a message. Counts need not match the size chip picked on screen 2.
- **"Finish setup" with every count at 0**: treated as "I'll add rooms later". No rooms are created, and the summary directs the owner to add rooms.
- **Which dorm a bed is in**: the wizard does not group beds into dorms. With the "Room-type prefix" or "Building / block" format, the owner can make the dorm visible in the number; otherwise they rename beds later (for example D1-B1).
- **Owner unticks everything**: applying an empty selection is refused with a message. To leave the hotel empty, the owner skips the wizard.
- **Hotel answers that point two ways** (for example up to 20 rooms with spa, pool and tours): the detection rules are applied in order, and the first that matches wins (Resort here). The owner can still switch presets.
- **Owner leaves mid-wizard**: nothing is saved on the server before "Finish setup". On return, the wizard starts again at screen 1. It is short enough that this costs about a minute.
- **Undo after the owner deleted some preset records by hand**: undo removes only what is still there, and still succeeds.
- **Undo while something new depends on a preset record** (for example the owner created a room by hand under a preset room type): undo is refused, and the message names the blocking records. The owner removes them or keeps the setup.
- **Undo, then apply again**: allowed. Each apply and undo is a separate entry in the event log.
- **A super admin impersonating the owner**: the wizard follows the same impersonation rules as any other write by that user, and the apply is audited with the super admin as the actor.
- **A suspended account or hotel**: the wizard is refused, like other hotel writes.

## Wizard Screens and Detection

### UX principles

- **Short**: at most 4 screens after the account step, and only 1 or 2 of them ask about the property. A typical owner finishes in about a minute.
- **One tap where possible**: property type is a set of picture cards, and tapping one moves on. Everything else uses chips, toggles and +/− steppers. The only typing is room counts and optional prices.
- **Smart defaults**: every screen after the first is pre-filled, so "Continue" always works without changing anything.
- **Details on demand**: preset contents and numbering formats are collapsed into one-line summaries with a "Customize" or "Change" link. Owners who don't care never see the detail.
- **Always a way out**: a progress bar ("Step 2 of 4"), Back keeps every answer, and "Skip for now" is on every screen.
- **Instant feedback**: the room-number preview and the totals update as the owner changes counts or settings, with no extra step.

### Screens

| # | Screen | What the owner does | Default |
|---|--------|---------------------|---------|
| 1 | **What kind of property is this?** | Taps one card: Hotel · Resort · B&B or guesthouse · Hostel · Serviced apartments or holiday rentals · Camp (beach or desert). Tapping moves on. | none (the only required choice) |
| 2 | **Tell us a bit more** *(only when screen 1 is Hotel)* | Picks a size chip (Up to 20 rooms · 21–80 · More than 80) and, optionally, the facilities chips (Spa or wellness · Pool or beach · Tours and excursions · Kids club). | 21–80, no facilities |
| 3 | **Here's your setup** | Sees the recommended preset, the reason, and a one-line summary ("5 room types · 3 teams · 7 task categories · 4 staff roles · 4 activity categories"). Can tap "Change" to pick another preset, or "Customize" to untick items. | recommended preset, everything ticked |
| 4 | **Add your rooms** | Sets a count per room type with +/− steppers and, optionally, a price per night. Numbering is one line with an Automatic / Custom switch. Custom opens the format picker inline, with live preview. "Finish setup" applies everything; "I'll add rooms later" applies without rooms. | counts 0, prices blank, Automatic numbering |
| — | **You're all set** | Sees what was created and the next steps (prices still at 0; add rooms if none). | — |

Owners of every property type other than Hotel see 3 screens. A Hotel owner sees 4.

### Detection rules (first match wins)

1. Screen 1 is Hostel → **Hostel**
2. Screen 1 is Serviced apartments → **Serviced apartments**
3. Screen 1 is Camp → **Camp**
4. Screen 1 is Resort, **or** (Hotel **and** at least two facility chips picked) → **Resort**
5. Screen 1 is B&B/guesthouse, **or** (Hotel **and** "Up to 20 rooms") → **Small hotel / B&B**
6. Otherwise → **City / business hotel**

Screen 3 names the reason in plain words, for example "Recommended because you have up to 20 rooms".

### Room numbering

On screen 4, numbering is set to Automatic (101, 102, 103 …) and shown as one line with a live preview, for example "Rooms 101–118". Switching to Custom shows the formats below, with the preset's suggested format pre-selected and its settings pre-filled. The preview updates as settings change.

| Format | Settings (default) | Example | Also records |
|--------|--------------------|---------|--------------|
| **Automatic** | none | 101, 102, 103 … | — |
| **Simple sequence** | Start number (1) · Pad to digits (none, 2 or 3) | 1, 2, 3 … or 001, 002 … | — |
| **By floor** | First floor (1) · Rooms per floor (20, from 1 to 99) | 101–120, 201–220 … | Floor on each room |
| **Room-type prefix** | Code per room type (from its name, e.g. DBL, TWN, STE; 1–5 letters) · Pad to digits (2) | DBL-01, DBL-02, TWN-01 … | — |
| **Building / block** | Block letters (A, B, C …) · Rooms per block (20, from 1 to 999) | A-101 … A-120, B-101 … | Building on each room |

Automatic is the same as Simple sequence starting at 101.

Rooms are numbered grouped by room type, in the order the preset lists the types. A number already used in the hotel is skipped, and numbering carries on with the next free one. How each format counts:
- **Simple sequence and Automatic:** one count runs across all room types.
- **By floor:** rooms fill floors in order. When a floor is full, the next room starts the next floor. A room type can span floors.
- **Room-type prefix:** each room type restarts its own count at 1.
- **Building / block:** rooms fill blocks in order, numbered 101, 102 … within each block. When a block is full, the next room starts the next letter.

Suggested format per preset: Small hotel / B&B → Simple sequence · City / business hotel → By floor · Resort → Building / block · Hostel → Room-type prefix · Serviced apartments → By floor · Camp → Simple sequence.

The owner's answers, room plan and the preset they applied are kept on the hotel, so the setup state ("not completed" or "completed with preset X") can be reported later.

## Preset Catalog

Every hotel already starts with a Housekeeping team (Cleaning, Inspection), a Maintenance team (Maintenance), and settings pointing at them (existing behaviour, SPEC-004 D7). Every preset builds on these defaults: they are matched by name, shown on screen 3 as "already set up" rather than as items to tick, kept by undo, and never created twice.

The presets contain no room-type prices, because prices depend on the hotel's currency and market. The owner can enter a price per night for each room type on the rooms screen. A room type left blank is created at 0, and the summary asks the owner to set its price. Staff-role permissions come only from the existing permission list. A preset never grants admin-only abilities (users, staff roles, hotel settings, AI advisor, usage).

### Staff roles (shared definitions)

| Role | Grants (business terms) |
|------|-------------------------|
| Front Desk | View and work reservations (create, update, assign/move room, no-show, vouchers), view availability, check guests in and out, view and edit guests, view and create activity bookings, view conversations, view the dashboard |
| Housekeeper | View rooms and update their housekeeping status, view and update tasks |
| Maintenance Technician | View rooms, set rooms out of order, view and update tasks |
| Supervisor | Everything Front Desk has, plus: create and delete tasks, manage teams and task categories, view transactions, view history |
| Guest Experience | View guests and conversations, view and manage activities and activity bookings, view and act on recommendations |

### 1. Small hotel / B&B

- **Room types**: Single (1 adult) · Double (2 adults, 1 double bed) · Twin (2 adults, 2 single beds) · Family (2 adults + 2 children)
- **Teams → task categories**: Housekeeping → Cleaning, Inspection · Maintenance → Maintenance · Front Desk → Guest request
- **Staff roles**: Front Desk, Housekeeper
- **Activity categories**: Dining, Local tours
- **Settings**: housekeeping team Housekeeping (Cleaning, Inspection) · maintenance team Maintenance (Maintenance)

### 2. City / business hotel

- **Room types**: Standard Single · Standard Double · Twin · Deluxe (2 adults, king bed) · Junior Suite (2 adults + 1 child)
- **Teams → task categories**: Front Office → Guest request, Concierge · Housekeeping → Cleaning, Inspection, Laundry · Maintenance → Maintenance, Preventive maintenance
- **Staff roles**: Front Desk, Housekeeper, Maintenance Technician, Supervisor
- **Activity categories**: Dining, Airport transfer, City tours, Meeting rooms
- **Settings**: housekeeping team Housekeeping (Cleaning, Inspection) · maintenance team Maintenance (Maintenance)

### 3. Resort

- **Room types**: Deluxe Room · Family Room (2 adults + 2 children) · Junior Suite · Suite (up to 4 guests) · Villa (up to 6 guests)
- **Teams → task categories**: Front Office → Guest request, Concierge · Housekeeping → Cleaning, Inspection, Turndown, Laundry · Maintenance → Maintenance, Preventive maintenance, Pool & grounds · Guest Experience → Activity setup, Excursion
- **Staff roles**: Front Desk, Housekeeper, Maintenance Technician, Supervisor, Guest Experience
- **Activity categories**: Spa & wellness, Water sports, Excursions, Kids club, Dining, Fitness
- **Settings**: housekeeping team Housekeeping (Cleaning, Inspection) · maintenance team Maintenance (Maintenance)

### 4. Hostel

- **Room types**: Dorm bed – mixed (1 guest) · Dorm bed – female only (1 guest) · Private Double · Private Twin
- **Dorm beds**: each dorm bed is its own room. On the rooms screen, dorm types are labelled "beds" rather than "rooms", and the count is the number of beds (for example 24 beds in four 6-bed dorms).
- **Teams → task categories**: Housekeeping → Cleaning, Inspection, Bed change · Maintenance → Maintenance · Front Desk → Guest request
- **Staff roles**: Front Desk, Housekeeper
- **Activity categories**: Walking tours, Social events, Pub crawls
- **Settings**: housekeeping team Housekeeping (Cleaning, Inspection) · maintenance team Maintenance (Maintenance)

### 5. Serviced apartments

- **Room types**: Studio (2 adults) · One-bedroom apartment (2 adults + 1 child) · Two-bedroom apartment (4 adults + 2 children)
- **Teams → task categories**: Housekeeping → Cleaning, Inspection, Linen change · Maintenance → Maintenance, Appliance check
- **Staff roles**: Front Desk, Housekeeper, Maintenance Technician
- **Activity categories**: Airport transfer, Grocery delivery, Local tours
- **Settings**: housekeeping team Housekeeping (Cleaning, Inspection) · maintenance team Maintenance (Maintenance)

### 6. Camp

A beach or desert camp, like those along the Nuweiba coast: simple huts with shared bathrooms, a few chalets with their own, and a large Bedouin tent for groups.

- **Room types**: Beach hut (2 adults, mattresses) · Family hut (2 adults + 2 children) · Chalet (2 adults + 1 child, own bathroom) · Bedouin tent (up to 6 guests)
- **Teams → task categories**: Housekeeping → Cleaning, Inspection, Shared bathrooms · Maintenance → Maintenance, Beach & grounds, Power & water · Front Desk → Guest request · Guest Experience → Activity setup, Excursion
- **Staff roles**: Front Desk, Housekeeper, Maintenance Technician, Guest Experience
- **Activity categories**: Dining, Snorkelling & diving, Desert safaris, Bedouin evenings
- **Settings**: housekeeping team Housekeeping (Cleaning, Inspection) · maintenance team Maintenance (Maintenance)

## Requirements *(mandatory)*

### Functional Requirements

**Registration and wizard flow**

- **FR-001**: The first registration step MUST create the owner's account and hotel exactly as today (same fields, same validation), then sign the owner in and direct them to the setup wizard.
- **FR-002**: The system MUST record, per hotel, whether setup is "not completed" or "completed", plus the preset applied and the answers given. Every new hotel, whether created at registration or added later, MUST start as "not completed".
- **FR-003**: The system MUST report a hotel's setup state to its owner when they sign in and when they view the hotel, so the frontend can offer the wizard.
- **FR-004**: The owner MUST be able to skip the wizard at any step. Skipping creates nothing and leaves the hotel "not completed".
- **FR-035**: The owner MUST be able to dismiss the setup reminder ("I'll set up myself"). A dismissed hotel MUST stay "not completed" and be reported as reminder dismissed, so no reminder is shown. Applying a preset MUST still be allowed afterwards. Undoing a setup MUST NOT bring back a reminder the owner had dismissed.

**Questions and detection**

- **FR-005**: The system MUST provide the wizard questions: property type, and for hotels the size and facilities, with their allowed answers and the condition for the hotel-only screen.
- **FR-006**: Given a full set of answers, the system MUST return the recommended preset using the detection rules in order, with the reason in plain words.
- **FR-007**: The system MUST reject a missing property type, a missing size for a hotel, answers that are not among the allowed ones, and size or facilities given for a property type other than Hotel.
- **FR-028**: Every wizard screen after the first MUST have defaults (see the Screens table), so the owner can complete setup by accepting them. The system MUST supply those defaults with the questions and presets.

**Preset preview and apply**

- **FR-008**: The system MUST list all six presets with their full contents, so the owner can preview any preset and switch between them.
- **FR-009**: The owner MUST be able to leave out individual items of the chosen preset. Leaving out a team MUST also leave out the task categories linked to it.
- **FR-010**: Applying a preset MUST create the selected room types, teams, task categories (each linked to its team), staff roles, activity categories, and any requested rooms, in that hotel only, then mark the hotel "completed".
- **FR-011**: Applying MUST be all-or-nothing. If any part fails, nothing is created and the hotel stays "not completed".
- **FR-012**: Applying MUST skip an item whose name matches an existing record of the same kind in the hotel (ignoring case), and MUST report these "existing" items in the result.
- **FR-013**: Applying MUST be refused for a hotel that is already "completed", including when two applies arrive at the same time. Only one may succeed.
- **FR-014**: The apply result MUST list what was created and what was skipped, including the rooms created per type with their numbers. It MUST include next-step hints: set the price of each room type still at 0, and add rooms if none were created.

**Rooms**

- **FR-020**: The rooms screen MUST let the owner set a count per kept room type, or choose to add rooms later. All counts at 0 MUST be treated as "later".
- **FR-034**: The rooms screen MUST accept an optional price per night for each kept room type, from 0 up to the largest price a room type accepts today, in the hotel's currency. A blank price MUST be stored as 0. The price MUST be applied even when no rooms are added.
- **FR-021**: When room counts are given, applying MUST create that many rooms of each type, as part of the same all-or-nothing apply. Each room MUST be available and clean.
- **FR-022**: Room numbers MUST follow the numbering format the owner chose, which is Automatic unless they switch to Custom. Numbers are grouped by room type in preset order, and any number already used in the hotel is skipped.
- **FR-024**: The system MUST list the numbering formats, their settings with defaults, and each preset's suggested format.
- **FR-025**: The system MUST return a numbering preview (first and last number per room type) for a given room plan and format, without creating anything. The preview MUST match exactly what applying would create.
- **FR-026**: The system MUST reject numbering settings outside the allowed ranges in the Numbering formats table. It MUST also reject two room types given the same prefix code, and a plan whose numbers would not all be distinct.
- **FR-027**: The "By floor" format MUST record each room's floor, and the "Building / block" format MUST record each room's building (the block letter).
- **FR-023**: The system MUST reject a room count below 0 or above 500, a total above 1,000, and a count for a room type that is not being created.
- **FR-029**: Applying MUST make sure each of the hotel's five housekeeping and maintenance settings (housekeeping team, cleaning and inspection task categories, maintenance team, maintenance task category) points at the record named in the preset's Settings line, filling only settings that are empty. A setting MUST stay empty when its team or category was unticked. When an item was skipped because a record with the same name already existed, the setting MUST point at that existing record. A setting the hotel already has MUST NOT be overwritten.
- **FR-015**: Staff roles created by a preset MUST grant only the permissions listed for them in the Preset Catalog, and never an admin-only ability.

**Undo**

- **FR-030**: The owner MUST be able to undo a hotel's setup while nothing depends on it. Undo is blocked when the hotel has any reservation, task or activity booking (deleted ones included, because they still refer to the hotel's room types and categories), when an employee holds a preset-created staff role or is a member of a preset-created team, or when a record not created by the preset points at a preset-created record (such as a hand-made room under a preset room type).
- **FR-031**: Undo MUST remove exactly the records the preset created, whatever they have been renamed to, and nothing else. It MUST empty the settings the preset filled in, and set the hotel back to "not completed". It MUST be all-or-nothing.
- **FR-032**: The system MUST report whether undo is available for a hotel and, when it isn't, what blocks it.
- **FR-033**: Undo MUST be recorded in the hotel's event log with the actor, the preset, and the counts of removed records.

**Access, isolation and audit**

- **FR-016**: Only the account owner MUST be able to use any setup endpoint (state, catalog, recommendation, preview, apply, undo, dismiss) for a hotel of their account. Other admins, employees and a super admin's own token MUST be refused.
- **FR-017**: Records created by a preset MUST belong to the target hotel alone and MUST NOT be visible to any other hotel.
- **FR-018**: Applying a preset MUST be recorded in the hotel's event log with the actor, the preset, the answers (property type, size, facilities) and the counts of created and existing items.
- **FR-019**: Records created by a preset MUST be ordinary records afterwards: editable and deletable through the existing screens, under the existing permissions.

### Key Entities

- **Setup Question**: One question of the wizard (property type, size, facilities). Has an identifier, text, allowed answers, whether it allows multiple answers, a default, and an optional condition on the property type.
- **Preset**: A named property type (one of six), with its list of room types, teams, task categories (each tied to a team), staff roles (each with its permissions) and activity categories. Presets are defined by the product, not edited by hotels.
- **Hotel Setup State**: Per hotel: "not completed" or "completed", whether the owner dismissed the reminder, the preset applied, the answers given (including the room answers), who applied it and when, the settings it filled in, and the list of records it created (so undo can find them after renames).
- **Room Plan**: Whether rooms are added now, and for each kept room type the number of rooms to create, plus the numbering format and its settings. It exists only for the apply and is kept as part of the answers.
- **Numbering Format**: One of the product-defined ways to number rooms (Automatic, Simple sequence, By floor, Room-type prefix, Building / block). Each has settings with defaults and allowed ranges.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: An owner can go from finishing the account step to a hotel with room types, teams and task categories in under 90 seconds, on at most 4 screens.
- **SC-007**: Accepting every default and adding rooms later, setup takes 3 taps for a non-hotel property (card, Continue, "I'll add rooms later") and 4 for a hotel. It is never more than 4 screens.
- **SC-008**: At least 80% of owners who start the wizard finish it rather than skipping or leaving.
- **SC-002**: Right after applying any preset, an owner can create a room and a task with no other configuration first (0 extra setup screens). An owner who added rooms in the wizard can also create a reservation straight away.
- **SC-003**: For each of the six property types, picking that card (and, for Hotel, 21–80 rooms with no facilities) recommends the matching preset in 100% of cases.
- **SC-004**: Applying a preset never produces duplicate records or half-applied setups, including when an apply is repeated or two arrive at the same time.
- **SC-005**: Among owners who complete the wizard, support requests of the form "I can't add a room / task because nothing exists" drop to zero.
- **SC-006**: At least 70% of newly registered owners apply a preset within their first session.

## Assumptions

- The multi-step screens belong to the frontend. The backend provides the questions, the recommendation, the preset contents, the apply action and the setup state. The account step keeps today's registration request unchanged.
- Rooms created by the wizard get a floor only with the "By floor" format, and a building only with "Building / block". Free-form numbering patterns (such as 1A or G-01) are out of scope; owners rename rooms afterwards.
- Activities themselves are not created, only activity categories. Recommendations still need the hotel to add active activities (existing behaviour).
- Prices typed in the wizard are in the hotel's currency (set at the account step). A room type left blank is created at 0.
- Preset item names are in English only, whatever the hotel's country. Owners rename items through the existing screens. Arabic or other translated presets are out of scope.
- Hotels that registered before this feature start as "not completed", so their owners can run the wizard once. Existing records are protected by the skip-by-name rule. (There is no production data yet.)
- The preset catalog is fixed in this release. Letting super admins edit presets is out of scope.
