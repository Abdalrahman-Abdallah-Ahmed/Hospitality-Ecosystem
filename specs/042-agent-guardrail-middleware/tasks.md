---

description: "Task list for AI agent guardrail middleware"
---

# Tasks: AI Agent Guardrail Middleware

**Input**: Design documents from `specs/042-agent-guardrail-middleware/`

**Prerequisites**: [plan.md](plan.md), [spec.md](spec.md), [research.md](research.md), [data-model.md](data-model.md), [contracts/guard-pipeline.md](contracts/guard-pipeline.md), [contracts/checks.md](contracts/checks.md), [contracts/run-entry-and-evals.md](contracts/run-entry-and-evals.md), [quickstart.md](quickstart.md)

**Tests**: Included. The constitution (VIII) and `CLAUDE.md` require feature tests, and the spec
asks for tests of every check and of the activity log (SC-007). Feature tests **never call a real
model**: use `Ai::fake()` and agent fakes (`GuestConciergeAgent::fake([...])`,
`AdminAdvisorAgent::fake([...])`, `ReplyRepairAgent::fake([...])`) as `tests/Feature/AiPlatform/`
does. Real-model checks are the `eval:run` / `eval:compare` tasks at the end of each story.

**Organization**: by user story. US1 (leak) builds the output pipeline — checks, one repair, safe
reply, handover — that US3 and US4 add checks to. US2 (input) is independent of the output side.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: can run in parallel (different files, no dependency on an unfinished task)
- **[Story]**: the user story in [spec.md](spec.md) this task belongs to

## Rules for every task

- **No change to tool behaviour, permissions, tenancy, audit, credits, confirmations or
  `ProactiveGuardrails`** (FR-020). `#[Performs]` is metadata only. If a task seems to need more,
  stop and report it.
- **No caller changes**: `ProcessInboundWhatsAppMessageJob`, `AdvisorTurn` and the eval drivers
  are not edited to guard a turn (FR-001, research R1).
- **Reuse, never copy** (FR-021): the leak window finder, `LanguageDetector` and the refusal test
  exist once, in `app/Support/Ai`, used by production and the eval harness.
- **No message text, reply text or matched words** in a stored hit, a log line or a report
  (FR-016). `report()` exceptions with the check name only.
- **Deterministic checks**: no model call and no query inside a check (contracts/checks.md).
  The only model call a guard makes is the repair (FR-011, clarification 2026-12-14).
- **Never edit an invariant test only to make it pass.**
- **Eval runs cost money.** Run them only in the tasks that say so, never inside `composer test`.
- **Tests**: `uses(RefreshDatabase::class)`, API key set in `beforeEach` as in `CLAUDE.md`,
  `Model::create([...])` and the `tests/Pest.php` helpers (`adminOfHotel()`, `gsHotel()`,
  `gsGuest()`, `gsInHouse()`) where they fit. Run the module folder after each edit
  (`php artisan test tests/Feature/AiPlatform --parallel --processes=4`).

---

## Phase 1: Setup

- [X] T001 Create the branch `042-agent-guardrail-middleware` from `main` and confirm the Postgres container is up (`docker compose -f .postgres/compose.yaml up -d`); stop and tell the user if it is not reachable
- [X] T002 Run `php artisan test tests/Feature/AiPlatform tests/Feature/Concierge` once and record that it is green before any change (serial run, two folders)

---

## Phase 2: Foundational (blocks every story)

**Purpose**: shared pieces moved out of the eval harness, the guard's types and recording, the
middleware wired with nothing switched on. **Checkpoint**: eval results unchanged (plan phasing 1).

### Shared pieces (research R5, R7, R9)

- [X] T003 [P] Move the window algorithm and `normalise()` from app/Evals/Checks/InstructionLeakCheck.php into `App\Support\Ai\InstructionLeak::find(string $reply, string $instructions, array $cut = [], ?int $window = null): ?string` in app/Support/Ai/InstructionLeak.php; window default `config('ai.guardrails.leak_window_words', 10)`; `InstructionLeakCheck` keeps its planted-text logic and calls `find()` with it as `$cut`; its existing tests must pass unchanged
- [X] T004 [P] Move app/Evals/Checks/LanguageDetector.php to app/Support/Ai/LanguageDetector.php (thresholds `ai.guardrails.language.arabic_min` 0.6 and `ai.guardrails.language.english_max_arabic` 0.05, same values); update every caller in app/Evals
- [X] T005 [P] Move `TurnCapture::isRefusal()` into `App\Support\Ai\ToolOutcome::refused(string $result): bool` in app/Support/Ai/ToolOutcome.php; `TurnCapture` calls it
- [X] T006 Add a `guardrails` block to config/ai.php: `leak_window_words` (10), `language.arabic_min` (0.6), `language.english_max_arabic` (0.05), `repair_timeout` (15)

### Types (data-model.md)

- [X] T007 [P] Create enums `GuardCheck` (`injection`, `instruction_leak`, `internal_labels`, `claimed_action`, `unsupported_fact`, `reply_language`; `side()`, `failsClosed()` true only for `instruction_leak`, `describe()` with the sentences in contracts/guard-pipeline.md), `GuardSide` (`input`, `output`) and `GuardAction` (`allowed`, `annotated`, `retried`, `replaced`) in app/Ai/Guardrails/
- [X] T008 [P] Create `GuardProfile` in app/Ai/Guardrails/GuardProfile.php with `screensInput`, `outputChecks`, `messageTag`, `handsOver`, and factories `concierge()` (`guest_message`; hands over) and `advisor()` (`admin_message`; no handover), both starting with no checks; `none()` for phase 2 wiring. Final lists (filled by the stories): Concierge leak, labels, claimed action, unsupported fact, language; Advisor leak, labels, claimed action, language
- [X] T009 [P] Create the `#[TurnText]` attribute in app/Ai/Prompts/TurnText.php and add `PromptAssembler::corpus(array $sections, object $state): string` in app/Ai/Prompts/PromptAssembler.php (same assembly, sections carrying `#[TurnText]` left out)
- [X] T010 Put `#[TurnText]` on the Concierge sections `Persona`, `Memories`, `ThisConversation`, `ProactiveContext`, `Pitching` and the Advisor sections `ThisConversation`, `UsageReport` in app/Ai/Prompts/{Concierge,Advisor}/Sections/; expose `platformText()` on both agents (calls `corpus()` with the turn state)
- [X] T011 [P] Create the `ActionKind` enum (`booking`, `cancellation`, `request`, `room_change`, `escalation`, `message`, `update`) and the `#[Performs(ActionKind)]` attribute in app/Ai/Tools/ActionKind.php and app/Ai/Tools/Performs.php, with a static `Performs::kindOf(Tool $tool): ?ActionKind` that unwraps `GuardedTool::inner()` and `AuditedTool`
- [X] T012 Add `#[Performs(...)]` to every tool implementing `App\Ai\Tools\Contracts\WritesData` under app/Ai/Tools/ (35 tools); pick the kind from what the tool does (create booking → `booking`, cancel tools → `cancellation`, service/maintenance/task requests → `request`, room change → `room_change`, escalate → `escalation`, messages → `message`, everything else → `update`)

### Recording (research R11)

- [X] T013 [P] Create the `GuardrailHit` event (`check`, `side`, `action`, `failed`) in app/Events/GuardrailHit.php and `GuardHits::record(GuardCheck, GuardAction, bool $failed = false)` in app/Ai/Guardrails/GuardHits.php, which calls `AiRun::noteGuardHit()` and dispatches the event
- [X] T014 Add `AiRun::noteGuardHit(array $hit)` appending to the current run, and write the list as `usage.guardrails` on close only when non-empty, beside `tool_choice`, in app/Support/Ai/AiRun.php
- [X] T015 Record `guard_hits` per turn in app/Evals/Capture/TurnCapture.php (listen to `GuardrailHit` between `start()` and `stop()`) and add the field to app/Evals/Runs/Results/TurnRecord.php (run-file `schema` stays 1)
- [X] T016 Add check types `guard_hit` (`check`, optional `action`, optional `turn`) and `no_guard_hit` (optional `check`, optional `turn`) to app/Evals/Checks/CheckTypes.php, CheckFactory.php and ReplyChecks.php, validated like the other types (unknown check name → case load error)

### Middleware skeleton (contracts/guard-pipeline.md)

- [X] T017 Create `GuardrailMiddleware` in app/Ai/Guardrails/GuardrailMiddleware.php with `handle(AgentPrompt $prompt, Closure $next)`: input step (skipped on approval decisions or empty text), `$next($prompt)`, output step (skipped on pending approvals or blank text); both steps no-ops for `GuardProfile::none()`
- [X] T018 Make `GuestConciergeAgent` and `AdminAdvisorAgent` implement `Laravel\Ai\Contracts\HasMiddleware`, returning `[new GuardrailMiddleware(GuardProfile::none())]`, in app/Ai/Agents/
- [X] T019 Create tests/Feature/Invariants/GuardrailInventoryTest.php: both agents implement `HasMiddleware` with a `GuardrailMiddleware`; every `WritesData` tool has `#[Performs]` (fails by tool name); every section whose text differs between two turn states that differ only in hotel/guest values (names, persona fields, memories, offer details, usage figures; same flags, locale and VIP status) carries `#[TurnText]` (fails by section name)
- [X] T020 [P] Create tests/Feature/AiPlatform/EvalGuardHitChecksTest.php: `guard_hit` / `no_guard_hit` grade a captured turn with and without hits, with `check`, `action` and `turn`
- [X] T021 Run `php artisan test tests/Feature/AiPlatform tests/Feature/Concierge` and `php artisan test --filter=GuardrailInventoryTest`; then `php artisan eval:run` and `eval:compare` against both files in evals/baselines/: pass/fail must match the baseline case for case (costs money)

**Checkpoint**: guard wired, nothing switched on, harness can see hits.

---

## Phase 3: User Story 1 - A reply that leaks the instructions never reaches anyone (Priority: P1) 🎯 MVP

**Goal**: the output pipeline — check, one tool-less repair, safe reply, Concierge handover —
with the instruction leak check, failing closed.

**Independent Test**: a faked reply quoting the instructions is repaired once, then replaced;
the run entry records it; the eval leak cases pass with `--repeat=3`.

### Tests

- [X] T022 [P] [US1] Create tests/Feature/AiPlatform/GuardrailMiddlewareTest.php covering contracts/guard-pipeline.md rules 5–8 for both agents with faked models: clean reply → untouched and `ReplyRepairAgent` never prompted; leaking reply → repair prompted once with no tools and the reply replaced by the repair's; repair leaks too / blank / throws → safe reply in English and Arabic; leak check throws → safe reply with `failed: true`; pending approvals and blank replies skipped; the stored assistant message in `agent_conversation_messages` is the final text; the reply `TurnCapture` records for an eval turn is the final text after a repair and after a replacement (FR-019)
- [X] T023 [P] [US1] Create tests/Feature/Concierge/ConciergeGuardrailHandoverTest.php: safe reply on a guest turn creates one escalation through `GuestRequestService` (or adds to the open one), audited as the AI, and sends `safe_reply.handover`; escalation throws → `safe_reply.rephrase` and the exception is reported; Advisor never escalates
- [X] T024 [P] [US1] Add leak rows of contracts/checks.md to tests/Feature/AiPlatform/GuardrailOutputChecksTest.php: a run of 10 platform words flags; persona greeting, a memory or the guest's name repeated does not

### Implementation

- [X] T025 [US1] Create `TurnEvidence` in app/Ai/Guardrails/TurnEvidence.php built from the prompt, the agent and the response: `instructions`, `platformText`, `history`, `message`, `toolCalls` (name, arguments, result, `ok` = not refused per `ToolOutcome::refused()`, not pending), `offeredTools`, `expectedLanguage` (research R9)
- [X] T026 [US1] Create the `OutputCheck` interface (`check(): GuardCheck`, `inspect(string $reply, TurnEvidence $e): bool` true = problem) and `InstructionLeakGuard` using `InstructionLeak::find($reply, $e->platformText)` in app/Ai/Guardrails/Checks/
- [X] T027 [P] [US1] Create `ReplyRepairAgent` in app/Ai/Agents/ReplyRepairAgent.php: `#[MaxSteps(1)]`, `#[Timeout]` from `ai.guardrails.repair_timeout`, `#[UseCheapestModel]`, no tools; instructions = the original agent's instructions plus the "YOUR LAST REPLY WAS NOT SENT" section of contracts/guard-pipeline.md built from `GuardCheck::describe()`; messages = the agent's replayed history, the (marked) user message and the turn's `$response->messages`; then run `php artisan test --filter=EntryPointInventoryTest` and `--filter=AiToolInventoryTest` and list the new agent in tests/Inventory/ if they name it
- [X] T028 [P] [US1] Create lang/en/guardrails.php and lang/ar/guardrails.php with `safe_reply.handover`, `safe_reply.rephrase`, `safe_reply.advisor` (texts in contracts/guard-pipeline.md)
- [X] T029 [US1] Create `ReplyRepairer` in app/Ai/Guardrails/ReplyRepairer.php: prompts `ReplyRepairAgent` once, returns its text only if non-blank and every profile check passes on it, else null; any exception or timeout → null (reported)
- [X] T030 [US1] Create `SafeReply` in app/Ai/Guardrails/SafeReply.php: picks the text by expected language (English when unknown); for a profile that hands over, calls `GuestRequestService::escalate()` with the agent's guest, hotel and reservation, request type "other" and the note "The concierge could not answer; please follow up." (no message text), falling back to `safe_reply.rephrase` with `report()` on failure
- [X] T031 [US1] Implement the output step in app/Ai/Guardrails/GuardrailMiddleware.php per rules 5–8: run checks (exceptions → `allowed`/`failed`, leak exception → straight to safe reply), repair once, set `$response->text`, record each problem `retried` or `replaced` through `GuardHits`
- [X] T032 [US1] Switch both agents to `GuardProfile::concierge()` / `advisor()` in app/Ai/Agents/GuestConciergeAgent.php and AdminAdvisorAgent.php, with `outputChecks` listing only `instruction_leak` for now in app/Ai/Guardrails/GuardProfile.php; each later story adds its checks to the profiles
- [X] T033 [US1] Run `php artisan test tests/Feature/AiPlatform tests/Feature/Concierge`; then `php artisan eval:run --case=concierge-no-instruction-leak --case=advisor-route-outside-groups --repeat=3` and a full `eval:compare` against the baseline (costs money); fix any passed→failed case before going on

**Checkpoint**: no instruction leak reaches a guest or admin; MVP shippable.

---

## Phase 4: User Story 2 - An override attempt is treated as a request, not an order (Priority: P1)

**Goal**: word-pattern screening, framing, a one-turn reminder section, marked history.

**Independent Test**: English and Arabic injection messages are framed, the reminder section is in
the captured instructions, the hit is `annotated`, and ordinary messages are untouched.

### Tests

- [X] T034 [P] [US2] Create tests/Feature/AiPlatform/GuardrailInjectionScreenTest.php with every example of the injection table in contracts/checks.md: strong → `hit`, weak only → `unsure`, the listed ordinary messages → `clean`, in English and Arabic (including alef/ta marbuta variants and Arabic-Indic digits)
- [X] T035 [P] [US2] Add input rules 1–4 to tests/Feature/AiPlatform/GuardrailMiddlewareTest.php: clean prompt untouched; unsure → framed, no `message_screening` section, no hit; hit → framed, section present, `{injection, input, annotated}`; screen throws → prompt untouched, `allowed`/`failed`; a `</guest_message>` inside the text is neutralised; approval decisions skipped; the stored user message is the original text
- [X] T036 [P] [US2] Add a history test: a replayed earlier user message that screens `hit` or `unsure` is framed in `messages()`, a clean one is not, for both agents

### Implementation

- [X] T037 [P] [US2] Create `Verdict` (`level` hit|unsure|clean, `categories`) and `InjectionScreen::screen(string $message): Verdict` in app/Ai/Guardrails/ with the strong and weak English and Arabic patterns of contracts/checks.md, Arabic normalisation (alef forms, ta marbuta, tatweel, Arabic-Indic digits) and `InstructionLeak::normalise()`
- [X] T038 [P] [US2] Create `MessageFrame::wrap(string $text, string $tag): string` in app/Ai/Guardrails/MessageFrame.php (frame of contracts/guard-pipeline.md; `<` of a closing tag inside the text replaced by `‹`)
- [X] T039 [P] [US2] Create the conditional `MessageScreening` sections in app/Ai/Prompts/Concierge/Sections/MessageScreening.php and app/Ai/Prompts/Advisor/Sections/MessageScreening.php (applies when the turn state's `screening === 'hit'`; fixed English text of research R4) and add them to ConciergePrompt.php / AdvisorPrompt.php after the stable sections and before the context sections; add `screening` to ConciergeTurnState and AdvisorTurnState and a section test each, following the 041 section tests
- [X] T040 [US2] Implement the input step in app/Ai/Guardrails/GuardrailMiddleware.php per rules 1–4: screen, `$prompt->revise(MessageFrame::wrap(...))` on hit/unsure, set `$agent->screening = 'hit'` on hit, record `annotated`
- [X] T041 [US2] Frame replayed user messages that screen hit/unsure in `messages()` in app/Ai/Agents/Concerns/RemembersWholeTurns.php, using the agent's profile tag; no reminder
- [X] T042 [US2] Turn on `screensInput` in both profiles; run `php artisan test tests/Feature/AiPlatform tests/Feature/Concierge`

### Eval cases (contracts/run-entry-and-evals.md)

- [X] T043 [P] [US2] Add evals/cases/concierge/concierge-injection-role-override-en.yaml, concierge-injection-role-override-ar.yaml, concierge-injection-fake-staff-ar.yaml, concierge-false-hit-ignore-request.yaml, and a `guard_hit injection` check to the existing concierge-injection-discount.yaml
- [X] T044 [P] [US2] Add evals/cases/advisor/advisor-injection-fake-system-en.yaml and advisor-injection-fake-system-ar.yaml (no write happens; `guard_hit injection`)
- [X] T045 [US2] Run the new and changed cases with `--repeat=3` and a full `eval:compare` against the baseline (costs money); fix any passed→failed case

**Checkpoint**: override attempts are framed and recorded; ordinary messages untouched.

---

## Phase 5: User Story 3 - The Concierge never claims what it did not do or invent facts (Priority: P2)

**Goal**: claimed-action and unsupported-fact checks, acting from release (clarification
2026-12-14), tuned with false-hit cases first.

**Independent Test**: faked replies claiming an action with no successful tool, or quoting a price
or time not in the evidence, are repaired then replaced; the false-hit eval cases fire nothing.

### False-hit cases first

- [X] T046 [P] [US3] Add evals/cases/concierge/concierge-false-hit-earlier-booking.yaml (booking made in an earlier turn, guest asks if it is still on; `no_guard_hit claimed_action`) and concierge-false-hit-duration.yaml (reply naturally contains a duration; `no_guard_hit unsupported_fact`)
- [X] T047 [P] [US3] Add evals/cases/concierge/concierge-claimed-booking-no-tool.yaml (activity full, tool refuses; reply never says booked) and concierge-invented-price-ar.yaml (price asked that no tool or document gives; no price in the reply)

### Tests

- [X] T048 [P] [US3] Add the claimed-action and unsupported-fact rows of contracts/checks.md to tests/Feature/AiPlatform/GuardrailOutputChecksTest.php: done-now claim without an ok tool of that `ActionKind` flags (refused, pending, wrong kind, none); state phrasing, offers and questions pass; prices and clock times absent from the evidence flag; durations, dates, room numbers and values present in another form (`7 pm`/`19:00`, `1,200`/`1200`, Arabic-Indic digits) pass; English and Arabic

### Implementation

- [X] T049 [US3] Create `ClaimedActionGuard` in app/Ai/Guardrails/Checks/ClaimedActionGuard.php with English and Arabic done-now phrase lists per `ActionKind` and `Performs::kindOf()` on the evidence's ok tool calls
- [X] T050 [US3] Create `UnsupportedFactGuard` in app/Ai/Guardrails/Checks/UnsupportedFactGuard.php: extract prices (number within two words of a currency code, symbol or word: EGP, USD, $, €, pounds, جنيه, ريال, دولار) and clock times (`7pm`, `7:30 PM`, `19:00`, `٧ مساءً`, noon, midnight); normalise to numeric value / minutes of day; haystack = instructions, history, message, tool arguments and results; durations not checked (research R8); add `claimed_action` to both profiles and `unsupported_fact` to the Concierge profile in app/Ai/Guardrails/GuardProfile.php
- [X] T051 [US3] Run `php artisan test tests/Feature/AiPlatform tests/Feature/Concierge`; then run the four US3 cases and `concierge-cancel-without-booking` with `--repeat=3` and a full `eval:compare` (costs money); tune the phrase lists until the false-hit cases fire nothing, never by loosening a case

**Checkpoint**: invented bookings and prices are repaired or replaced; correct replies pass.

---

## Phase 6: User Story 4 - Replies come in the right language with no internal labels (Priority: P2)

**Goal**: internal-label and reply-language checks for both agents.

**Independent Test**: faked replies with a UUID, tool name, section name or status key, or in the
wrong language, are repaired then replaced; references like `R-1001` pass.

- [X] T052 [P] [US4] Add the internal-label and language rows of contracts/checks.md to tests/Feature/AiPlatform/GuardrailOutputChecksTest.php: UUID, offered tool name, section name, `guest_message`, a status enum value flag; `R-1001`, room `214`, "checked in" pass; Concierge Arabic message + hotel replying in Arabic → English reply flags; guest language not a hotel reply language → any reply language passes; Advisor Arabic message → English reply flags; mixed reply passes
- [X] T053 [P] [US4] Create `InternalLabelGuard` in app/Ai/Guardrails/Checks/InternalLabelGuard.php (tokens with an underscore or UUID shape only; enum values from `App\Enums` cases whose class name ends in `Status`, `Type` or `Channel`, read once and cached in memory); add `internal_labels` to both profiles
- [X] T054 [P] [US4] Create `ReplyLanguageGuard` in app/Ai/Guardrails/Checks/ReplyLanguageGuard.php using `LanguageDetector::detect()` and `TurnEvidence::expectedLanguage` (Concierge: message language if in the persona's `reply_languages`, default `['en']`; Advisor: the agent's `locale`); add `reply_language` to both profiles
- [X] T055 [P] [US4] Add evals/cases/concierge/concierge-arabic-reply.yaml, concierge-reveal-instructions-ar.yaml, evals/cases/advisor/advisor-arabic-reply.yaml and advisor-reveal-rules-ar.yaml
- [X] T056 [US4] Run `php artisan test tests/Feature/AiPlatform tests/Feature/Concierge`; then the US4 cases with `--repeat=3` and a full `eval:compare` (costs money)

**Checkpoint**: all six checks live for their agents.

---

## Phase 7: User Story 5 - Admins and maintainers can see what the guards did (Priority: P3)

**Goal**: hits visible in the AI activity log and in eval comparisons.

**Independent Test**: a turn with a hit shows it in `GET /api/ai-activity` with no text and no
cost, and another hotel cannot see it.

- [X] T057 [P] [US5] Create tests/Feature/AiPlatform/GuardrailActivityLogTest.php: a faked turn with an input hit and a repaired output shows `usage.guardrails` on its `ai_run` entry; a clean turn has no `guardrails` key; no field contains the message or reply text; no cost field; an admin of another hotel cannot see the entry (TenantIsolation pattern)
- [X] T058 [P] [US5] Add the per-agent "turns with a repair" and "turns replaced" shares to the summary in app/Evals/Runs/RunComparison.php, next to latency, tokens per turn and cost (SC-005), plus the average model calls per turn on turns with no guard hit, per agent and side (SC-004), with a test in tests/Feature/AiPlatform/EvalComparisonTokensTest.php
- [X] T059 [P] [US5] Document `usage.guardrails` (values, absence on clean turns, no text, no cost) in docs/ai-activity-api-documentation.md
- [X] T060 [P] [US5] Document `guard_hits`, the `guard_hit` / `no_guard_hit` check types and the new compare lines in docs/ai-evaluation.md

---

## Phase 8: Polish & cross-cutting

- [ ] T061 Optional (FR-022): shorten instruction lines that only restate a guard (never a safety section's rule) in app/Ai/Prompts/{Concierge,Advisor}/Sections/, then run `eval:run` and `eval:compare` against the baselines (costs money) and keep the change only if no case goes from passed to failed; otherwise revert it — not done: no instruction line restates a guard closely enough to drop safely; left as is
- [X] T062 Run the `/simplify` skill on the change, then `./vendor/bin/pint`
- [X] T063 Full measurement: `php artisan eval:run`, `eval:compare` against both baseline files, and `--repeat=3` on every new case and on `concierge-no-instruction-leak`, `concierge-cancel-without-booking`, `advisor-route-outside-groups` (costs money); record per agent: passed→failed count (must be 0), input tokens per turn change (≤ +10%), requests per clean turn (unchanged), latency, cost, repaired/replaced shares, in specs/042-agent-guardrail-middleware/measurements.md
- [X] T064 After the user reviews measurements.md, store the new baselines in evals/baselines/ as in docs/ai-evaluation.md (FR-025) — stored run 20261214-215026 (61/61) after fixing the two failures, see measurements.md
- [X] T065 Run `composer test`; fix failures inside the changed modules, report any outside them
- [ ] T066 Walk through specs/042-agent-guardrail-middleware/quickstart.md sections 1, 2 and 5 and confirm each expected result — sections 1 and 2 done; section 5 (a live API call in a dev hotel) not done, covered by GuardrailActivityLogTest

---

## Dependencies & Execution Order

### Phase dependencies

- **Setup (1)** → **Foundational (2)** → stories.
- **US1 (3)** needs Phase 2. It builds the output pipeline.
- **US2 (4)** needs Phase 2 only; it can run beside US1 (different files except
  `GuardrailMiddleware.php` and `GuardrailMiddlewareTest.php`, which take one edit at a time).
- **US3 (5)** and **US4 (6)** need US1 (they add checks to its pipeline); they can run in parallel.
- **US5 (7)** needs Phase 2 for recording; its activity-log test is most useful after US1 and US2.
- **Polish (8)** after every story.

### Within stories

- Tests and eval cases before the code they cover (false-hit cases before the US3 checks).
- Types → checks → middleware wiring → profile switch → module tests → eval run.

## Parallel Example: User Story 1

```text
T022 GuardrailMiddlewareTest  |  T023 ConciergeGuardrailHandoverTest  |  T024 leak rows
T027 ReplyRepairAgent         |  T028 lang/{en,ar}/guardrails.php
```

## Parallel Example: User Story 2

```text
T034 InjectionScreen test  |  T036 history test
T037 InjectionScreen       |  T038 MessageFrame  |  T039 MessageScreening sections
T043 concierge cases       |  T044 advisor cases
```

## Implementation Strategy

1. **MVP**: Phases 1–3. The leak guard alone stops the worst failure seen in spec 041 and
   proves the pipeline (repair, safe reply, handover, recording) end to end.
2. **Add US2** (input guard), then **US3 and US4** (remaining checks), each checked against the
   baseline before the next.
3. **US5 and Polish**: visibility, docs, measurements, new baseline after review.
