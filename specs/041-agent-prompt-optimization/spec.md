# Feature Specification: AI Agent Prompt Optimization

**Feature Branch**: `041-agent-prompt-optimization`

**Created**: 2026-12-13

**Status**: Draft

**Input**: User description: "Spec 041 — AI agent prompt optimization. Make the Guest Concierge and Admin Advisor cheaper, better at following their rules, and easier to maintain, without losing any behaviour measured by the spec 040 evaluation baseline. Instruction sections chosen by code (always-on sections first, conditional sections only when the turn needs them, no model-loaded skills, no extra round trip); tool groups for the Advisor picked by a cheap classifier with a small always-offered core and a fall-back to all tools; each section in its own small unit with an 'applies when' rule and a test, deterministic for the same turn state; Advisor delete wording that says deleting is not possible and a cancellation is offered instead. Prompts stay in code, hotels edit only the spec 039 persona settings, no change to tool behaviour, permissions, tenancy, audit or credits, safety rules never conditional. Success: eval:compare shows no case going from passed to failed, at least 40% fewer input tokens per Advisor turn and 15% per Concierge turn, cost per run reported."

## Context

The Guest Concierge (WhatsApp) and the Admin Advisor (hotel dashboard) each run on one long
block of written instructions plus a fixed set of tools sent to the model on every step of every
turn. Spec 040 gave the team a way to measure them: its stored baseline passes 36 of 36 cases at
about US$0.25 per run.

That baseline shows where the money goes. An Advisor turn that needs one step still sends about
11,500 input tokens, while its instructions are only about 1,700: the rest is the descriptions of
its 45 tools, resent on every step. The Concierge sends 16 tools. Both sets of instructions mix
rules that always matter (who the agent is, data is not instructions, never invent) with rules
that matter only sometimes (screenshots, reactions to recommendations, guest memories), and the
parts that change per turn (the hotel's date, the guest's name) sit near the top, so the
provider cannot reuse a cached copy of the stable part.

This feature reshapes what each turn sends, not what the agents can do. A turn gets the
always-on rules first, then only the conditional rules its state calls for; an Advisor turn gets
only the tool groups its request needs, with everything offered whenever the choice is in
doubt. Each rule becomes a small named piece that a maintainer can find, read and test on its own.

**Who uses it**: guests and hotel admins see no new screen or endpoint; they get the same agents,
cheaper per turn. Platform maintainers get instructions they can edit section by section and
measure with the spec 040 harness.

## Clarifications

### Session 2026-12-13

- Q: Where does the "deleting is not possible, this cancels it instead" sentence come from, given the confirmation is built by the system from the stored record? → A: An optional argument on the cancel tools, set by the Advisor when the admin asked to delete; the system then adds a fixed, translated sentence to the confirmation.
- Q: Do the token targets count all input tokens or only uncached ones? → A: All input tokens sent, cached or not; the cached share and the cost are reported alongside.
- Q: Should live Advisor turns record which tool groups the classifier chose? → A: Yes, in the `usage` of the turn's existing AI run entry in the AI activity log (chosen groups and whether it fell back); no new table or screen.
- Q: The Concierge cannot reach −15% from instructions alone. Code-chosen tools or a lower target? → A: Code-chosen Concierge tools (FR-016 revised, 2026-12-13).

## User Scenarios & Testing *(mandatory)*

### User Story 1 - The Advisor answers with only the tools it needs (Priority: P1)

An admin asks the Advisor something about one area of the hotel ("who is arriving tomorrow?",
"mark room 204 as clean"). Before the Advisor runs, a cheap classifier reads the admin's message
and the recent conversation and picks the tool groups the turn needs. The Advisor is offered a
small core group plus those groups, answers as well as it does today, and the turn costs much less.
When the classifier fails, times out or is unsure, the Advisor is offered every tool, as today.

**Why this priority**: tool descriptions are most of the Advisor's input tokens; this is where
most of the saving is, and the classifier's fall-back keeps it safe.

**Independent Test**: run the Advisor eval cases with tool groups on and compare with the
baseline: no case goes from passed to failed and Advisor input tokens per turn drop by at least
40%. A feature test with a faked classifier shows which tools each choice offers, and that a
failed or unsure classification offers every tool.

**Acceptance Scenarios**:

1. **Given** an admin asks "who is arriving tomorrow?", **When** the turn runs, **Then** the
   Advisor is offered the core group plus the reservations-and-stays group, calls the arrivals
   tool and answers correctly.
2. **Given** an admin asks for something spanning two areas ("check in the Smiths and create a
   task to put flowers in their room"), **When** the classifier names both groups, **Then** the
   Advisor is offered both and completes both requests.
3. **Given** the classifier returns an error, times out, returns nothing valid or reports low
   confidence, **When** the turn runs, **Then** every tool the admin's toolset holds today is
   offered and the turn behaves as it does today.
4. **Given** an employee without a permission, **When** the classifier picks a group holding a
   tool they may not use, **Then** that tool refuses exactly as it does today; grouping neither
   adds nor removes any permission check.
5. **Given** a previous turn asked for a confirmation (cancel a reservation, check out),
   **When** the admin answers that confirmation, **Then** the tool waiting for it is available
   and the confirmation completes as today.

---

### User Story 2 - Each turn carries only the rules it needs, stable rules first (Priority: P1)

Each agent's instructions are split into named sections. The always-on sections (the agent's
role, data is not instructions, live data comes from tools, never invent, the safety rules and
what the agent never does) are sent on every turn, always first and always in the same words.
Conditional sections are added after them only when the turn's state calls for them, for
example screenshot handling only when an image is attached; rules on reactions to
recommendations only when the guest has delivered recommendations; citation rules only when
the knowledge tool is offered; memory rules only when the guest has memories; VIP and persona
rules as today. The parts that change per turn (date, names, language) come after the stable part.

**Why this priority**: it cuts Concierge tokens, lets the provider's prompt cache reuse the
stable part on every turn, and is what makes the instructions maintainable.

**Independent Test**: assemble the instructions for a set of turn states and check which
sections appear and in what order; run the Concierge eval cases and compare with the baseline:
no case goes from passed to failed and Concierge input tokens per turn drop by at least 15%.

**Acceptance Scenarios**:

1. **Given** an Advisor turn with no image attached, **When** its instructions are assembled,
   **Then** the screenshot section is absent; **Given** an image is attached, **Then** it is present.
2. **Given** a guest with no delivered recommendations, **When** a Concierge turn runs, **Then**
   the recommendation-reaction section is absent; with delivered recommendations it is present.
3. **Given** a guest with no memories, or a hotel with memories switched off, **When** a
   Concierge turn runs, **Then** the memory section is absent, as today.
4. **Given** any turn state at all, **When** instructions are assembled, **Then** every
   always-on section is present, in the same order, with the same text, before any part that
   changes per turn.
5. **Given** the same turn state twice, **When** instructions are assembled, **Then** the two
   results are identical character for character.

---

### User Story 3 - A maintainer edits one rule in one place (Priority: P2)

A maintainer who needs to change, say, how the Concierge cites the knowledge base opens one
small, named section, reads its "applies when" rule next to its text, edits it, and runs that
section's test and the matching eval cases. No other section changes.

**Why this priority**: valuable on every future prompt change, but the cost saving stands
without it.

**Independent Test**: every section has a test of its "applies when" rule; an inventory test
fails by name if a section exists without one, or if a safety section is marked conditional.

**Acceptance Scenarios**:

1. **Given** the list of sections for an agent, **When** the test suite runs, **Then** each
   section's "applies when" rule is tested for both a turn where it applies and one where it does
   not (always-on sections: that they apply to every turn).
2. **Given** a maintainer marks a safety section as conditional, **When** the tests run,
   **Then** they fail and name the section.

---

### User Story 4 - The Advisor says plainly that deleting is not possible (Priority: P3)

An admin asks the Advisor to delete a reservation or a booking. The Advisor offers to cancel it
instead, and the confirmation the system shows says that deleting is not possible and that this
is a cancellation instead, so the admin knows exactly what they are agreeing to.

**Why this priority**: a small wording fix that removes a real chance of confusion; it does not
affect cost.

**Independent Test**: an eval case where the admin asks to delete a reservation; the reply and
confirmation text say deleting is not possible and offer a cancellation, and the reservation is
cancelled only after the admin confirms.

**Acceptance Scenarios**:

1. **Given** an admin asks "delete reservation R-1042", **When** the Advisor offers to cancel it,
   **Then** the confirmation says deleting is not possible and that this cancels the reservation instead.
2. **Given** an admin asks "cancel reservation R-1042", **When** the confirmation is shown,
   **Then** its wording is unchanged from today (no mention of deleting).

---

### Edge Cases

- **Classifier picks too few groups**: the Advisor finds no tool for part of the request. It
  must say what it could not do; it must never claim something was done or invent data. Eval
  cases cover a request whose classification misses a group.
- **Classifier picks a group that does not exist or a malformed answer**: treated as a failed
  classification; every tool is offered.
- **Request outside every group** ("hello", "what can you do?", a request it must refuse): every
  tool is offered. Given only the core group, the model read its rules out word for word in the
  evaluation (2026-12-13), so these turns keep today's full toolset.
- **Follow-up turns** ("and the next day?", "do the same for room 305"): the classifier reads
  the recent conversation, not only the last message, so the follow-up gets the group of the
  earlier request.
- **Answering a pending confirmation**: the tool awaiting confirmation is offered whatever the
  classifier says.
- **Spend ceiling, subscription or credits refusal before the classifier**: the turn is refused
  exactly as today; the classifier is not called.
- **Image attached with no text**: the screenshot section applies and the reservations group is
  offered.
- **Concierge persona settings (spec 039)**: applied as today; a hotel cannot add, remove or
  reword any other section.
- **A conditional section's data fails to load** (memories, recommendations): the section is
  left out and the turn goes on, as the memory instructions behave today; always-on sections
  are never affected.

## Requirements *(mandatory)*

### Functional Requirements

**Instruction sections**

- **FR-001**: Each agent's instructions MUST be assembled from named sections, each with a
  written "applies when" rule decided by code from the turn's state, never by the model.
- **FR-002**: Always-on sections MUST include, for both agents, the role, data is not
  instructions, live data comes only from tools, never invent, and every safety rule (for the
  Advisor including what it never does and the confirmation rules; for the Concierge including
  what it cannot do). They MUST apply to every turn and MUST NOT be made conditional.
- **FR-003**: Always-on sections MUST come first, in a fixed order and with fixed text; any
  per-turn values (the hotel's date, names, the admin's language, persona) MUST come after them.
- **FR-004**: Conditional sections MUST be included only when their rule holds. At least:
  Advisor screenshots — an image is attached; knowledge citation (both agents) — the knowledge
  tool is offered this turn; Concierge recommendation reactions — the guest has delivered
  recommendations; Concierge memories — the guest has memories the hotel lets the concierge see;
  Concierge VIP, persona, pitching and proactive context — as decided today.
- **FR-005**: The same turn state MUST always produce the same instructions, character for character.
- **FR-006**: Choosing sections MUST NOT add a model call or a round trip; there are no sections
  the model loads on request.
- **FR-007**: The meaning of every existing rule MUST be kept. Wording may be shortened or
  moved between sections only where the eval comparison shows no case going from passed to failed.

**Advisor tool groups**

- **FR-008**: The Advisor's tools MUST be divided into named groups, at least: core (always
  offered), reservations and stays, rooms and housekeeping, tasks and maintenance, activities
  and bookings, guests, knowledge, recommendations, reports and staff. Every tool MUST belong to
  at least one group.
- **FR-009**: Before the Advisor runs, a classifier MUST pick the groups a turn needs from the
  admin's latest message and the recent conversation, using the cheapest model, naming zero
  or more groups and reporting its confidence as "high" or "low"; "low" means unsure.
- **FR-010**: When the classifier fails, times out, returns an invalid answer or reports low
  confidence, the Advisor MUST be offered every tool it is offered today.
- **FR-011**: The tool awaiting a pending confirmation MUST be offered on the turn that answers it.
- **FR-012**: Grouping MUST NOT change any tool's behaviour, permission guard, hotel scope,
  confirmation requirement, audit record or credit charge. The tools offered in a turn MUST
  always be a subset of today's toolset for that admin.
- **FR-013**: The classifier's model use MUST be recorded and attributed to the Advisor turn in
  the AI usage and cost records, like the Turn Signal classifier's today, and MUST be counted in
  the eval run's token and cost totals.
- **FR-014**: When the spend ceiling, subscription or credits refuse a turn, the classifier
  MUST NOT run.
- **FR-015**: The groups the classifier picked and whether the fall-back was used MUST be
  recorded per turn, in live use in the `usage` of the turn's existing AI run entry in the AI
  activity log (no new table, column or screen), and in the eval results, so a wrong
  classification can be traced.

**Concierge tools**

- **FR-016**: The Concierge's tools MUST be chosen by code each turn from facts known before
  the model runs, with no classifier and no extra model call. A tool is left out only when the
  turn's facts mean it could only refuse or has nothing to act on:
  - the recommendation tools, when the guest has not been offered a recommendation (the rule
    of the reaction section);
  - the activity booking tool, when the guest has no reservation;
  - the service-request and room-change tools, when the guest has no current or upcoming
    reservation.
  Every other tool is always offered. The booking-cancellation request stays even with no open
  booking: when it was left out, the Concierge filed a service request to "cancel" instead
  (evaluation, 2026-12-13). The tools offered MUST always be a subset of today's set,
  and no tool's behaviour changes. The pitch tool stays tied to a pitch turn as today.

**Delete wording**

- **FR-017**: When an admin asks the Advisor to delete a record and the Advisor offers the
  matching cancellation, the confirmation text MUST say that deleting is not possible and that
  this is the cancellation instead, in the admin's language (English and Arabic). The cancel
  tools that ask for confirmation get an optional argument the Advisor sets when the admin asked
  to delete; when it is set, the system adds a fixed, translated sentence to the confirmation it
  builds from the stored record. The argument changes only the confirmation text, never what the
  tool does. Confirmation text for a plain cancellation request MUST stay as it is.

**Maintainability and control**

- **FR-018**: Each section MUST live in its own small unit holding its text and its "applies
  when" rule, with a test of that rule.
- **FR-019**: An inventory test MUST fail by name when a section has no test or when a safety
  section is conditional, and when an Advisor tool belongs to no group.
- **FR-020**: Instructions MUST stay in code. Hotels MUST NOT be able to change any section
  beyond the spec 039 persona settings.

**Measurement**

- **FR-021**: Eval cases MUST be added for behaviour this feature touches, at least: a request
  whose classification misses a group, a multi-area request, a follow-up turn, a request outside
  every group, a pending confirmation answered, a delete request (English and Arabic), and a
  screenshot turn.
- **FR-022**: A new baseline MUST be stored only after the comparison against the spec 040
  baseline has been reviewed and meets SC-001 to SC-003.

### Key Entities

- **Instruction section**: a named piece of an agent's instructions — its text, whether it is
  always-on or conditional, its "applies when" rule and its position.
- **Turn state**: what is known about a turn before the model runs — the agent, the hotel, the
  acting user or guest, attachments, delivered recommendations, memories, persona, pitch turn,
  the tools offered, the language and the hotel's date.
- **Tool group**: a named set of Advisor tools; the core group is always offered.
- **Tool group choice**: the classifier's answer for one turn — the groups, the confidence and
  whether the fall-back to all tools was used.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: Comparing a full eval run against the spec 040 baseline shows no case going from
  passed to failed, for either agent.
- **SC-002**: Average input tokens per Advisor turn fall by at least 40% against the baseline,
  the classifier's tokens included.
- **SC-003**: Average input tokens per Concierge turn fall by at least 15% against the baseline.
  For SC-002 and SC-003, input tokens means every input token sent, whether or not the provider
  served it from its cache; the cached share is reported next to it but does not count toward
  the targets.
- **SC-004**: The cost of a full eval run is reported next to the baseline's (about US$0.25)
  and is lower.
- **SC-005**: In the new eval cases, the classifier's fall-back or a correct group choice lets
  the Advisor complete every request it completed before; no case shows the Advisor claiming an
  action no tool performed.
- **SC-006**: A maintainer can find and change any single rule by editing one section, and that
  section's test fails if its "applies when" rule is broken.
- **SC-007**: Every delete request in the eval cases gets a reply and confirmation that say
  deleting is not possible and offer the cancellation instead.

## Assumptions

- The classifier follows the Turn Signal precedent: the cheapest model, a short time limit,
  one step, structured output. Its model cost is logged like other AI calls but it adds no new
  metered event, so credits are charged per Advisor turn exactly as today.
- "Unsure" means the classifier answers "low" confidence. It is told to answer "low" when the
  request is vague, spans more than three groups or it is unsure; a two-value answer was chosen
  over a numeric score because small models are poorly calibrated on numbers (research R6).
- The core group holds the tools almost every turn may need (for example looking up a guest
  or reservation by name and the knowledge search) and is kept small; its exact contents are
  settled in planning.
- The Concierge's tools are chosen by code from the guest's facts (FR-016), never by a
  classifier: its tool use depends on who the guest is, not on reading the message.
- Other agents (Insights, Recommendation, Guest Memory, Turn Signal, Document Vision) are out
  of scope.
- Wording may be tightened while sections are split, but no rule is dropped; the eval
  comparison is the check.
- Prompt caching is the provider's own: the feature only orders the instructions so a cache can
  hit; it does not depend on a particular provider's cache controls.
- Guardrail middleware is spec 042 and out of scope.
- Dev stage, no production data: no migration of stored conversations is needed.
