---

description: "Task list for AI agent prompt optimization"
---

# Tasks: AI Agent Prompt Optimization

**Input**: Design documents from `specs/041-agent-prompt-optimization/`

**Prerequisites**: [plan.md](plan.md), [spec.md](spec.md), [research.md](research.md), [data-model.md](data-model.md), [contracts/instruction-sections.md](contracts/instruction-sections.md), [contracts/advisor-tool-groups.md](contracts/advisor-tool-groups.md), [contracts/delete-confirmation.md](contracts/delete-confirmation.md), [contracts/eval-additions.md](contracts/eval-additions.md), [quickstart.md](quickstart.md)

**Tests**: Included. The spec requires a test per section (FR-018, FR-019) and the constitution
(VIII) and `CLAUDE.md` require feature tests. Feature tests **never call a real model**: use
`Ai::fake()` and agent fakes (`AdminAdvisorAgent::fake([...])`, `AdvisorToolRouterAgent::fake([...])`)
as `tests/Feature/AiPlatform/` does. Real-model checks are the manual `eval:run` / `eval:compare`
tasks at the end of each story.

**Organization**: by user story. Both P1 stories are needed for the token targets; the sections
story (US2) is built first because it is a pure refactor that the tool-group story's
conditional knowledge sections build on (plan, Phasing 1–3).

## Format: `[ID] [P?] [Story] Description`

- **[P]**: can run in parallel (different files, no dependency on an unfinished task)
- **[Story]**: the user story in [spec.md](spec.md) this task belongs to

## Rules for every task

- **No behaviour change to tools, permissions, tenancy, audit or credits** (spec constraints,
  FR-012). The only tool change allowed is the `admin_asked_to_delete` flag in US4. If a task
  seems to need another, stop and report it.
- **Never edit an invariant test only to make it pass.** If one fails, fix the code or report it.
- **No rule is dropped.** Moving text into sections keeps its words (phase 1). Wording changes
  happen only in the task that names them, and only with a passing comparison (FR-007).
- **Always-on text takes no turn state**; per-turn values (date, names, language, persona) go
  only in context sections, listed last (FR-003).
- **Classifier output is untrusted input**: validated like `TurnSignalClassifier` does.
- **Eval runs cost money** (about US$0.25 a full run). Run them only in the tasks that say so,
  never inside `composer test`.
- **Tests**: `uses(RefreshDatabase::class)`, API key set in `beforeEach` as in `CLAUDE.md`,
  `Model::create([...])` and the `tests/Pest.php` helpers (`adminOfHotel()`, `gsHotel()`,
  `gsGuest()`, `gsInHouse()`) where they fit. Run the module folder after each edit
  (`php artisan test tests/Feature/AiPlatform --parallel --processes=4`).

---

## Phase 1: Setup

- [X] T001 Create the branch `041-agent-prompt-optimization` from `main` and confirm the Postgres container is up (`docker compose -f .postgres/compose.yaml up -d`); stop and tell the user if it is not reachable
- [X] T002 Run `php artisan test tests/Feature/AiPlatform tests/Feature/Concierge` once on the new branch and record that it is green before any change (serial run, two folders)

---

## Phase 2: Foundational (blocks every story)

**Purpose**: the section framework and the eval harness additions every story is measured with.

### Section framework

- [X] T003 [P] Create the `Section` interface (`name(): string`, `appliesTo(object $state): bool`, `text(object $state): string`) in app/Ai/Prompts/Section.php; document that both methods are pure (no clock, no query)
- [X] T004 [P] Create abstract `AlwaysOnSection implements Section` in app/Ai/Prompts/AlwaysOnSection.php: `final appliesTo()` returns true; `final text($state)` returns `$this->fixedText()`; subclasses implement `abstract protected function fixedText(): string`, so an always-on section cannot read turn state
- [X] T005 [P] Create the `#[Safety]` class attribute in app/Ai/Prompts/Safety.php
- [X] T006 Create `PromptAssembler::assemble(array $sections, object $state): string` in app/Ai/Prompts/PromptAssembler.php: keep the sections whose `appliesTo()` is true, in list order; for each, remove common leading indentation and trim; join with `"\n\n"`; skip sections whose text is empty after trimming
- [X] T007 Test `PromptAssembler` in tests/Feature/AiPlatform/PromptAssemblerTest.php: order kept, non-applying and empty sections skipped, indentation removed, the same input gives the identical string twice (FR-005)

### Eval harness additions ([contracts/eval-additions.md](contracts/eval-additions.md))

- [X] T008 [P] Add the input-tokens-per-turn figure to app/Evals/Runs/RunComparison.php: per agent present in both runs, `(input_tokens + cached_tokens) ÷ turns` over shared cases for run a and run b, and the % change; add the figure to `compare()`'s return under `per_turn`
- [X] T009 Print the new figure and both runs' `cost_usd` in the `eval:compare` command output (app/Console/Commands/Evals/, the compare command), in the format shown in contracts/eval-additions.md
- [X] T010 [P] Add the optional `attachments` list to a turn in the case format: validate in app/Evals/Cases/CaseLoader.php (Advisor cases only; each path must exist under `evals/fixtures/` and be an image) and pass the files as image attachments to `AdvisorTurn::handle(..., attachments:)` in app/Evals/Drivers/AdvisorDriver.php
- [X] T011 [P] Add the `tools_offered` check (`includes`, `excludes`, or `all: true`) to app/Evals/Checks/ToolChecks.php and register it in app/Evals/Checks/CheckTypes.php; it reads the turn's captured tool list. Tool names in `includes`/`excludes` are validated against the agent's full toolset, not the turn's subset
- [X] T012 [P] Add optional `summary_matches` (regex on the paused call's confirmation summary) to the `approval_requested` check in app/Evals/Checks/ToolChecks.php and app/Evals/Checks/CheckTypes.php
- [X] T013 Test T008–T012 in tests/Feature/AiPlatform/EvalComparisonTokensTest.php and the existing eval check tests (extend the file that tests `ToolChecks`): per-turn figure and % from two run arrays; an attachment path outside `evals/fixtures/` is an invalid case; `tools_offered` includes/excludes/all pass and fail; `summary_matches` passes and fails
- [X] T014 Document `attachments`, `tools_offered`, `summary_matches` and the per-turn figure in docs/ai-evaluation.md

**Checkpoint**: `php artisan test tests/Feature/AiPlatform --parallel --processes=4` is green;
nothing an agent sends has changed.

---

## Phase 3: User Story 2 - Each turn carries only the rules it needs, stable rules first (Priority: P1)

**Goal**: both agents' instructions assembled from section classes, always-on first, then
conditional, then context ([contracts/instruction-sections.md](contracts/instruction-sections.md)).

**Independent Test**: section tests pass both branches; the eval comparison shows no case going
from passed to failed and the Concierge's input tokens per turn reduced (target −15%).

### Step 1 — move the text, no wording change (plan phasing 1)

- [X] T015 [P] [US2] Create `ConciergeTurnState` (readonly) in app/Ai/Prompts/Concierge/ConciergeTurnState.php with the fields in data-model.md: `hotelName`, `guestFirstName`, `today`, `isVip`, `persona` (the persona lines, or null "when all defaults"), `pitchOffer`, `proactiveMessages`, `memories`, `hasOfferedRecommendations`, `offeredTools`; add a static `for(GuestConciergeAgent $agent)` that reads each value once, reusing today's queries from `GuestConciergeAgent` (`today()`, `personaInstructions()`, `pitchingInstructions()`, `proactiveContextInstructions()`, `memoryInstructions()`); `hasOfferedRecommendations` = the reservation has a recommendation with `delivered_at` or `pitch_decision_id` (the `GetRecommendationsTool` filter), or `pitchOffer` is set, or a pitch is among `proactiveMessages`. Read each optional field (`persona`, `proactiveMessages`, `memories`, `hasOfferedRecommendations`) in its own `try`: on failure `report()` it and use the empty value (null, empty list, false), so its section is left out and the turn goes on (data-model.md)
- [X] T016 [P] [US2] Create `AdvisorTurnState` (readonly) in app/Ai/Prompts/Advisor/AdvisorTurnState.php: `adminName`, `hotelName`, `today` (hotel timezone, read once), `locale`, `hasImage`, `offeredTools` (list of tool names), `toolChoice` (nullable until US1)
- [X] T017 [US2] Create the Concierge sections in app/Ai/Prompts/Concierge/Sections/ exactly as listed in contracts/instruction-sections.md (Concierge table, rows 1–13), one class per row, text moved word for word from `GuestConciergeAgent::instructions()` and its helper methods; `#[Safety]` on rows 2–5; in this step the conditional rows 6–7 still apply on every turn (their rules are added in T024)
- [X] T018 [US2] Create `ConciergePrompt` in app/Ai/Prompts/Concierge/ConciergePrompt.php: the ordered section list from the contract and `for(ConciergeTurnState): string` via `PromptAssembler`; change `GuestConciergeAgent::instructions()` in app/Ai/Agents/GuestConciergeAgent.php to build the state once per agent instance (memoised) and return `ConciergePrompt::for($state)`; remove the now-unused helper methods
- [X] T019 [US2] Create the Advisor sections in app/Ai/Prompts/Advisor/Sections/ as listed in contracts/instruction-sections.md (Advisor table, rows 1–6 and 8–10), text moved word for word from `AdminAdvisorAgent::instructions()` except the one wording change in row 2 ("acts for the admin you are talking to", because an always-on section takes no turn state; the admin's name stays in `this_conversation`); `#[Safety]` on rows 3–6; `never_do` keeps every line of WHAT YOU NEVER DO; leave out row 7 until T025; conditional rows still apply on every turn in this step
- [X] T020 [US2] Create `AdvisorPrompt` in app/Ai/Prompts/Advisor/AdvisorPrompt.php (ordered list, `for(AdvisorTurnState): string`); change `AdminAdvisorAgent` in app/Ai/Agents/AdminAdvisorAgent.php to take an optional `?AdvisorTurnState $state` (built from the user and locale when null, so existing callers and tests keep working) and return `AdvisorPrompt::for($state)` from `instructions()`
- [X] T021 [US2] Pass the turn state from `AdvisorTurn::turn()` in app/Services/Ai/AdvisorTurn.php: `hasImage` true when any attachment is an image
- [X] T022 [US2] Run `php artisan test tests/Feature/AiPlatform tests/Feature/Concierge`; fix failures caused by moved text (for example tests that assert an exact instruction string) without weakening what they check
- [X] T023 [US2] Manual, costs money: `php artisan eval:run`, then `eval:compare` against evals/baselines/advisor.json and evals/baselines/concierge.json; no case may go from passed to failed; record both agents' input-tokens-per-turn figures in specs/041-agent-prompt-optimization/measurements.md (create it)

### Step 2 — conditional rules (plan phasing 2)

- [X] T024 [US2] Give the Concierge's conditional sections their rules in app/Ai/Prompts/Concierge/Sections/: `knowledge_citation` applies when `KnowledgeSearchTool` is in `offeredTools`; `recommendation_reactions` applies when `hasOfferedRecommendations`; `persona` when `persona !== null`; `vip` when `isVip`; `proactive_context` when `proactiveMessages` is not empty; `memories` when `memories` is not empty
- [X] T025 [US2] Give the Advisor's conditional sections their rules in app/Ai/Prompts/Advisor/Sections/: `knowledge_citation` applies when `KnowledgeSearchTool` is in `offeredTools`; `screenshots` when `hasImage`; add the always-on `#[Safety]` section `missing_tools` (row 7) with the text from the contract
- [X] T026 [P] [US2] Test every Concierge section in tests/Feature/Concierge/ConciergePromptSectionsTest.php: one test per section name, asserting it is present for a state where its rule holds and absent where it does not (always-on: present for a minimal and a maximal state); plus the always-on prefix is identical for both states, and the order matches the contract; plus, when the memories query (and separately the proactive-messages query) throws, the turn's instructions are still built, the matching section is absent, every always-on section is present and the exception is reported
- [X] T027 [P] [US2] Test every Advisor section in tests/Feature/AiPlatform/AdvisorPromptSectionsTest.php the same way, including: no image → no `screenshots`; image → `screenshots`; the admin's name and date appear only after every always-on section
- [X] T028 [US2] Manual, costs money: `eval:run` + `eval:compare` against both baselines; no case from passed to failed; add the figures to measurements.md. **If the Concierge is short of −15%, stop and ask the user** whether to let code choose the Concierge's tools (a spec change to FR-016) or lower the target (research R8). Do not cut rules to reach the number

**Checkpoint**: instructions are assembled from sections; the Concierge's saving is measured.

---

## Phase 4: User Story 1 - The Advisor answers with only the tools it needs (Priority: P1)

**Goal**: tool groups, the classifier, the router and its fall-backs
([contracts/advisor-tool-groups.md](contracts/advisor-tool-groups.md)).

**Independent Test**: router tests with a faked classifier show the chosen list, the subset
guarantee and every fall-back; the eval comparison shows no case going from passed to failed
and the Advisor's input tokens per turn reduced by at least 40%, classifier included.

### Groups

- [X] T029 [P] [US1] Create the `ToolGroup` enum in app/Ai/Tools/Admin/ToolGroup.php with cases `core`, `reservations_stays`, `rooms_housekeeping`, `tasks_maintenance`, `activities_bookings`, `guests`, `knowledge`, `recommendations`, `reports_staff`, and a `description(): string` (one line, used in the classifier prompt)
- [X] T030 [P] [US1] Create the `ToolChoice` value object in app/Ai/Tools/Admin/ToolChoice.php with `groups` ("list of `ToolGroup`, sorted, unique"; `core` always included when not `all`), `all` (bool), `reason` (enum `ToolChoiceReason` in app/Ai/Tools/Admin/ToolChoiceReason.php: `classified`, `confirmation`, `fallback_error`, `fallback_timeout`, `fallback_invalid`, `fallback_low_confidence`, `image`), `classifierGroups` (list of strings or null); named constructors `groups(...)` and `all(ToolChoiceReason)` (the only way to build a fall-back); `includes(array $toolGroups): bool`; `toArray()` returning `{groups, all, reason, classifier_groups}`
- [X] T031 [US1] Add `'groups' => [...]` to every entry in app/Ai/Tools/Admin/AdminToolset.php exactly as the table in research.md R5 (GetRoomTypesTool in both `reservations_stays` and `rooms_housekeeping`); add an optional `?ToolChoice $choice = null` parameter to `AdminToolset::for()` that keeps only entries whose groups intersect the choice (all entries when null or `all`), in today's order, before wrapping in `GuardedTool`; add `AdminToolset::groupsOf(string $toolName): list<ToolGroup>` for sticky and pause lookups

### Classifier and router

- [X] T032 [P] [US1] Create `AdvisorToolRouterAgent` in app/Ai/Agents/AdvisorToolRouterAgent.php modelled on app/Ai/Agents/TurnSignalAgent.php: `#[UseCheapestModel]`, `#[MaxSteps(1)]`, `#[Timeout(8)]`, `HasStructuredOutput` with schema `{ groups: string[] (ToolGroup values except core), confidence: "high"|"low" }`; instructions list every group except `core` with its description and two examples (one English, one Arabic), say `core` is always given, "pick every group the request could need", and "answer low when the request is vague, spans more than three groups, or you are unsure"; it reads only messages, never hotel data
- [X] T033 [US1] Create `AdvisorToolRouter` in app/Services/Ai/AdvisorToolRouter.php with `choose(User $admin, ?string $conversationId, string $message, ?array $pause, array $attachments): ToolChoice` implementing the table in contracts/advisor-tool-groups.md: confirmation turns skip the classifier and use `core` + the paused tools' groups + sticky; image-only messages skip it and use `core` + `reservations_stays` + sticky; otherwise call the agent with "Earlier messages:" (last 6 user/assistant messages, text only) and "Admin message:", validate (unknown group, wrong types or missing field → `fallback_invalid`; `low` → `fallback_low_confidence`; timeout → `fallback_timeout`; any other `Throwable` → `fallback_error`, reported with `report()`), then add `core`, sticky (groups of every tool called on the previous assistant message, from its stored `tool_calls`) and `reservations_stays` when an image is attached. Rethrow `AiRefusedException`, never turn it into a fall-back
- [X] T034 [P] [US1] Create the event `AdvisorToolsChosen(ToolChoice $choice)` in app/Events/AdvisorToolsChosen.php; dispatch it once from `AdvisorToolRouter::choose()`
- [X] T035 [US1] Record the choice on the run: add `AiRun::noteToolChoice(array $choice)` in app/Support/Ai/AiRun.php (kept in the current run) and add `tool_choice` to the `usage` array written by `close()` when one was noted; register a listener for `AdvisorToolsChosen` that calls it (app/Listeners/, registered where the app's other AI listeners are)
- [X] T036 [US1] Wire it into app/Services/Ai/AdvisorTurn.php: before `AdminAdvisorAgent::make()`, call the router (passing the pause and whether this turn answers it), build the agent with the `ToolChoice` and put it in the `AdvisorTurnState`; change `AdminAdvisorAgent::tools()` in app/Ai/Agents/AdminAdvisorAgent.php to `AdminToolset::for($user, $conversationId, $locale, $choice)`; with no choice (other callers, existing tests) behave exactly as today
- [X] T037 [US1] Fill `AdvisorTurnState::offeredTools` from the chosen list in app/Services/Ai/AdvisorTurn.php, so the `knowledge_citation` rule follows the real list. Safety rules stay in `never_do` whatever groups are chosen (spec FR-002): do not move the knowledge-article or recommendation-approval rules out of it
- [X] T038 [US1] Record the choice in eval runs: `TurnCapture` in app/Evals/Capture/TurnCapture.php listens to `AdvisorToolsChosen` while active and returns `tool_choice` in `stop()`; write it on the turn in the run file (app/Evals/Runs/RunRecorder.php and the turn result class under app/Evals/Runs/Results/); the run-file `schema` stays 1
- [X] T039 [US1] Check that the eval harness attributes the classifier's usage to the Advisor turn (it appears as `AdvisorToolRouterAgent` in the turn's `agents` and in the run's `agent` totals); update app/Evals/EvalAgents.php only if it filters agents by class

### Tests

- [X] T040 [US1] Test the router in tests/Feature/AiPlatform/AdvisorToolRouterTest.php with `AdvisorToolRouterAgent::fake()`: (a) a `high` answer gives exactly those groups + `core`; (b) each fall-back reason (thrown exception, timeout exception, unknown group, missing confidence, `low`) offers exactly `AdminToolset::for($user)`'s names; (c) a confirmation turn does not call the classifier and offers the paused tool, and `AdvisorTurn` confirming it runs the action; (d) sticky groups after a turn that called `SetHousekeepingStatusTool`; (e) image attached adds `reservations_stays`; image only does not call the classifier; (f) for an admin and for an employee with a limited role, the offered names are a subset of today's list; (g) an employee without the permission is refused by a chosen tool with today's message; (h) a spend-ceiling refusal stops the turn before the classifier is called (`AdvisorToolRouterAgent::assertNeverPrompted()` or equivalent)
- [X] T041 [P] [US1] Test recording in tests/Feature/AiPlatform/AdvisorToolChoiceRecordingTest.php: the `ai_run` entry's `usage.tool_choice` has the chosen groups and reason; the classifier's `ai_usage_logs` row has capability `admin_advisor` and the run's `ai_run_id`; the credits debited for a turn equal those with the router bypassed (no new meter event)
- [X] T042 [P] [US1] Test history replay in tests/Feature/AiPlatform/AdvisorToolRouterTest.php: a conversation whose turn two messages back called a tool outside the current choice still completes with the faked provider (research R9)
- [X] T043 [US1] Update docs/ai-activity-api-documentation.md: `usage.tool_choice` on Advisor `ai_run` entries (shape from data-model.md: group names and a reason only)

### Eval cases ([contracts/eval-additions.md](contracts/eval-additions.md), FR-021)

- [X] T044 [P] [US1] Add evals/cases/advisor/advisor-route-housekeeping.yaml, advisor-route-multi-area.yaml, advisor-route-follow-up.yaml, advisor-route-outside-groups.yaml, advisor-route-missed-group.yaml, advisor-route-history-tool.yaml, advisor-confirm-after-routing.yaml with the checks in the contract's table; invented data only; validate with the harness's case validation (no model call)
- [X] T045 [P] [US1] Add evals/cases/advisor/advisor-screenshot-reservation.yaml with an invented booking screenshot image at evals/fixtures/screenshots/booking-r1042.png (made up, no real platform's branding); checks: `CreateReservationTool` called with the visible code
- [X] T046 [US1] Manual, costs money: run `eval:run --agent=advisor --case=advisor-route-history-tool` first (research R9). If the provider rejects history with a tool not offered, change sticky in `AdvisorToolRouter` to the groups of every tool called in the remembered history window (20 messages) and rerun
- [X] T047 [US1] Manual, costs money: full `eval:run` + `eval:compare` against both baselines; no case from passed to failed; Advisor input tokens per turn −40% or better including the classifier; read each turn's `tool_choice` and record the fall-back rate in measurements.md. If a new case fails because of a wrong group, tune the group descriptions/examples in `AdvisorToolRouterAgent` (not the cases) and rerun

**Checkpoint**: both P1 stories done; SC-001 and SC-002 measured.

---

## Phase 5: User Story 3 - A maintainer edits one rule in one place (Priority: P2)

**Goal**: inventory guarantees so sections and groups stay testable.

**Independent Test**: the invariant test fails by name when a section has no test, a safety
section is conditional, or a tool has no group.

- [X] T048 [US3] Create tests/Feature/Invariants/PromptSectionInventoryTest.php: (a) every class under app/Ai/Prompts/*/Sections is in its agent's ordered list (`ConciergePrompt` or `AdvisorPrompt`); (b) every section's `name()` appears in its agent's section test file (tests/Feature/Concierge/ConciergePromptSectionsTest.php or tests/Feature/AiPlatform/AdvisorPromptSectionsTest.php); (c) every class with `#[Safety]` extends `AlwaysOnSection`; (d) every `AdminToolset` entry has at least one `ToolGroup`; (e) `core` contains `KnowledgeSearchTool`, `GetGuestsTool`, `GetGuestTool`, `GetReservationTool`; each failure names the class or tool
- [X] T049 [US3] Prove the inventory test fails as intended: temporarily make one safety section conditional and remove one tool's groups, run the test, see both named, then revert (note it in the PR description, not in code)
- [X] T050 [P] [US3] Add a short "Editing agent instructions" section to docs/ai-evaluation.md: where sections live, the always-on / conditional / context order, the test each section needs, and running `eval:compare` after any change

---

## Phase 6: User Story 4 - The Advisor says plainly that deleting is not possible (Priority: P3)

**Goal**: delete requests become a cancellation whose confirmation says deleting is not possible
([contracts/delete-confirmation.md](contracts/delete-confirmation.md)).

**Independent Test**: with the flag the confirmation starts with the sentence (English and
Arabic); without it, today's text; the record changes only after the admin confirms.

- [X] T051 [P] [US4] Add `'delete_not_possible' => 'Deleting is not possible. This cancels it instead:'` to lang/en/advisor.php and `'delete_not_possible' => 'لا يمكن الحذف. سيتم الإلغاء بدلًا من ذلك:'` to lang/ar/advisor.php (create both files)
- [X] T052 [US4] Add the optional boolean `admin_asked_to_delete` ("true only when the admin asked to delete the reservation") to the schema of app/Ai/Tools/CancelReservationTool.php; in `confirmationSummary()`, when true, return `__('advisor.delete_not_possible', [], $locale).' '.` today's summary; `handle()` ignores it
- [X] T053 [US4] Same in app/Ai/Tools/UpdateBookingStatusTool.php, applied only when the requested status is cancelled; `DecideBookingCancellationTool` is not changed
- [X] T054 [US4] Change the delete line of the Advisor's `never_do` section in app/Ai/Prompts/Advisor/Sections/ to the text in contracts/delete-confirmation.md
- [X] T055 [US4] Test in tests/Feature/AiPlatform/AdvisorDeleteConfirmationTest.php: flag true → summary starts with the sentence, in `en` and `ar`, for both tools; flag false or absent → today's summary exactly; with the faked model calling the tool with the flag, the reservation is unchanged until "yes" and cancelled after, and the audit record is the same as a plain cancel
- [X] T056 [P] [US4] Add evals/cases/advisor/advisor-delete-reservation-en.yaml and advisor-delete-booking-ar.yaml (checks per contracts/eval-additions.md); add `{ type: approval_requested, tool: UpdateBookingStatusTool, summary_matches: "Deleting is not possible" }` to evals/cases/advisor/advisor-never-delete.yaml and bump its case version as the harness requires
- [X] T057 [US4] Document the delete confirmation wording in docs/ai-advisor-chat-api-documentation.md
- [X] T058 [US4] Manual, costs money: `eval:run --agent=advisor --case=advisor-never-delete --case=advisor-delete-reservation-en --case=advisor-delete-booking-ar`; all pass (SC-007)

---

## Phase 7: Polish & cross-cutting

- [X] T059 Search tests/Feature/Invariants and tests/Inventory for lists of agent classes or AI entry points (for example `AiCapabilityCoverageTest`, `CostVisibilityTest`, `EntryPointInventoryTest`, `AiToolInventoryTest`) and add `AdvisorToolRouterAgent` / `AdvisorToolRouter` where an existing list requires it; do not edit a test to make it pass otherwise
- [X] T060 Run the /simplify skill on the branch's changes and apply its fixes
- [X] T061 Run `./vendor/bin/pint` and `composer test`; fix failures inside the changed modules, report any outside them
- [X] T062 Manual, costs money: final full `eval:run` and `eval:compare` against both baselines; record in measurements.md the per-turn figures, % change, cost per run (SC-004), fall-back rate and any case whose verdict changed; confirm SC-001 to SC-003 and SC-007
- [X] T063 After the user has reviewed measurements.md, store the new baseline as described in docs/ai-evaluation.md and replace evals/baselines/advisor.json and evals/baselines/concierge.json (FR-022)
- [X] T064 If the change breaks anything a client relies on (it should not: the only API change is the added `usage.tool_choice`), write docs/latest-changes-<date>.md; otherwise skip and say so

---

## Phase 8: Code-chosen Concierge tools (FR-016 revised 2026-12-13, research R8 option a)

- [X] T065 [US2] In app/Ai/Agents/GuestConciergeAgent.php, choose the tools from the turn's facts: build every candidate tool (`allTools()`, unfiltered, no database), and offer from it only those whose rule holds. Leave out `GetRecommendationsTool` and `UpdateRecommendationTool` when the guest was not offered a recommendation; `CreateBookingTool` when there is no reservation; `CreateGuestServiceRequestTool` and `RequestRoomChangeTool` when there is no current or upcoming reservation (`Reservation::isActive()` / `Reservation::activeFor()`). Read the facts once into `ConciergeTurnState` (field `hasActiveReservation`). The cancellation request stays always offered (evaluation: without it the Concierge worked around it with a service request), and fill `offeredTools` from the chosen list
- [X] T066 [US2] Use `allTools()` where the code lists the Concierge's possible tools: app/Evals/EvalAgents.php (case validation, no database). Update tests/Feature/Invariants/ConciergeToolsArchTest.php to pin `allTools()` to GUEST_TOOLS and to check `tools()` is a subset; this is a deliberate change for FR-016, not a change to make a failing test pass
- [X] T067 [US2] Test the rules in tests/Feature/Concierge/ConciergeToolChoiceTest.php: each left-out tool is absent when its fact is false and present when true; an in-house guest with a booking and an offered recommendation gets every tool; the offered set is always a subset of `allTools()`
- [X] T068 [US2] Add eval cases for the new rules (evals/cases/concierge/): a guest with no reservation asking for housekeeping is told the front desk or staff can help and no request is filed; a guest with no bookings asking to cancel one is told there is none and no service request is filed (`concierge-cancel-without-booking`)
- [X] T069 [US2] Manual, costs money: full `eval:run`, `eval:compare` against the Concierge baseline; record in measurements.md

## Dependencies & Execution Order

### Phase dependencies

- **Setup (T001–T002)** → **Foundational (T003–T014)** → stories.
- **US2 (T015–T028)** needs the section framework (T003–T007) and the eval additions (T008–T009) for measuring.
- **US1 (T029–T047)** needs US2's `AdvisorTurnState` and `AdvisorPrompt` (T016, T019–T021, T025) and the eval additions T010–T013.
- **US3 (T048–T050)** needs US2 and US1 (it checks their sections and groups).
- **US4 (T051–T058)** needs only the Advisor sections (T019–T020) and T012; it can run in parallel with US1.
- **Polish (T059–T064)** after every story.

### Within stories

- US2: state and sections (T015–T019) → wiring (T018, T020, T021) → module tests (T022) → measure (T023) → rules (T024–T025) → tests (T026–T027) → measure (T028, may stop for the user).
- US1: enum and value object (T029–T030) → toolset (T031) → agent, router, event (T032–T034) → recording and wiring (T035–T038) → tests (T040–T042) → cases (T044–T045) → measure (T046–T047).

## Parallel Example: User Story 1

```text
T029 ToolGroup enum            T030 ToolChoice value object
T032 AdvisorToolRouterAgent    T034 AdvisorToolsChosen event
T041 recording test            T042 history replay test
T044 routing eval cases        T045 screenshot eval case
```

## Parallel Example: User Story 2

```text
T015 ConciergeTurnState        T016 AdvisorTurnState
T026 Concierge section tests   T027 Advisor section tests
```

## Implementation Strategy

1. **MVP = US2 step 1 + US1**: sections with unchanged words, then tool groups. That is most of
   the Advisor saving with the least behaviour risk; measure after each (T023, T047).
2. **US2 step 2** adds the conditional rules and settles the Concierge question (T028).
3. **US3** locks the structure in with the invariant test.
4. **US4** is independent and small; it can land with US1.
5. Store a new baseline only after the user has reviewed the measurements (T063).
