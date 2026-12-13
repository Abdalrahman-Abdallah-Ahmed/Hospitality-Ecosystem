# Research: AI Agent Prompt Optimization

All unknowns from the Technical Context and the spec's planning-deferred items, resolved.

## R1 — How sections are represented and assembled

**Decision**: one PHP class per section under `app/Ai/Prompts/{Concierge,Advisor}/Sections`,
implementing `Section` (`name()`, `appliesTo($state)`, `text($state)`). Always-on sections
extend `AlwaysOnSection`, whose `appliesTo()` is final and true and whose `text()` takes no turn
state, so their words cannot vary. Safety sections carry a `#[Safety]` attribute. An ordered
list per agent (`ConciergePrompt`, `AdvisorPrompt`) is the only place order is decided;
`PromptAssembler` keeps the sections that apply, trims each, joins them with one blank line and
strips the heredoc indentation.

**Rationale**: a class gives the text and its rule one home and one test (FR-018); the abstract
always-on class makes "fixed text, every turn" a type rule rather than a convention; the
attribute lets an inventory test check that safety is never conditional (FR-019).

**Alternatives considered**: Blade or Markdown files per section (text and rule would live in
two places, and the rule needs PHP anyway); one array of closures in each agent (no per-section
test target, easy to grow back into a heredoc); model-loaded "skills" (ruled out by the spec:
an extra round trip and the model decides).

## R2 — Turn state, and where it is built

**Decision**: a read-only `ConciergeTurnState` / `AdvisorTurnState` built once, before the
model is prompted, holding everything a rule reads (see [data-model.md](data-model.md)). The
Concierge builds it in its constructor path (`instructions()` memoises it per instance); the
Advisor gets it from `AdvisorTurn`, which already knows the attachments and the pause. The
date is read once into the state, so the eval capture's second call to `instructions()` returns
the same text.

**Rationale**: determinism (FR-005) needs every input fixed before assembly; queries such as
memories and proactive messages run once instead of per call.

**Alternatives considered**: sections querying the database themselves (non-deterministic
across the two `instructions()` calls, and repeated queries).

## R3 — Order, and what counts as per-turn

**Decision**: order is always-on (fixed text, a fixed order) → conditional (fixed text, chosen
by rule) → the turn context block (date, names, hotel, language, persona, VIP, pitch,
proactive messages, memories). Everything with a value from the database or the clock is in
the last block, including the persona (it differs per hotel).

**Rationale**: providers cache a matching prefix; today the Advisor's first line carries the
admin's name and date, so no two admins or days share a prefix. With fixed text first, every
turn of an agent shares the always-on prefix, and turns with the same conditional set share
more.

**Alternatives considered**: putting conditional sections after the context block (worse:
the context changes far more often than the conditional set).

## R4 — The conditional rules

**Decision**:

| Agent | Section | Applies when |
| --- | --- | --- |
| Advisor | Screenshots of reservations | the message has an image attachment |
| Advisor | Knowledge citation | `KnowledgeSearchTool` is offered this turn (always, while it is in core — R6) |
| Concierge | Recommendation reactions | the reservation has a recommendation the guest was offered (delivered or pitched, the `GetRecommendationsTool` filter), or this turn may pitch, or a pitch was sent proactively in the last 24 h |
| Concierge | Knowledge citation | `KnowledgeSearchTool` is offered (always today) |
| Concierge | Memories | the guest has memories the hotel lets the concierge use (today's rule) |
| Concierge | VIP, persona, pitching, proactive context | today's rules, unchanged |

The knowledge-article "own wording only" rule and the recommendation "one at a time, only ones
the admin named" rule are safety rules (spec FR-002): both stay whole in the always-on
`never_do` section, whatever groups are offered.

**Rationale**: each rule is decided from facts known before the model runs. Tool-dependent
sections key off the actual offered list, so a fall-back to all tools brings their rules back
with them.

**Alternatives considered**: keying the recommendation section to "delivered" only (drops the
follow-up-task rule for pitched activities, which the current text covers).

## R5 — Advisor tool groups

**Decision**: `ToolGroup` enum, each `AdminToolset` entry lists its groups; one tool may be in
two groups. Sizes are tokens of name + description + schema.

| Group | Tools | ~tokens |
| --- | --- | --- |
| `core` (always) | KnowledgeSearchTool, GetGuestsTool, GetGuestTool, GetReservationTool | ~380 |
| `reservations_stays` | GetReservationsTool, GetRoomTypesTool, GetAvailabilityTool, GetStaysTool, CreateReservationTool, UpdateReservationTool, CancelReservationTool, AssignRoomsTool, MoveRoomTool, CheckInTool, CheckOutTool, NoShowTool | ~3,200 |
| `rooms_housekeeping` | GetRoomsTool, GetRoomTypesTool, GetHousekeepingBoardTool, CreateRoomTool, SetHousekeepingStatusTool, SetRoomOutOfOrderTool, UpdateOutOfOrderTool, ReturnRoomToServiceTool | ~1,050 |
| `tasks_maintenance` | GetTasksTool, GetTaskCategoriesTool, GetMaintenanceTool, CreateTaskTool, UpdateTaskTool, ReportTaskIssueTool | ~1,070 |
| `activities_bookings` | GetActivitiesTool, GetBookingsTool, CreateActivityTool, CreateActivityBookingTool, UpdateBookingStatusTool, DecideBookingCancellationTool | ~1,400 |
| `guests` | CreateGuestTool, UpdateGuestTool | ~380 |
| `knowledge` | CreateKnowledgeArticleTool, UpdateKnowledgeArticleTool | ~300 |
| `recommendations` | GetRecommendationsForReviewTool, DecideRecommendationTool | ~330 |
| `reports_staff` | GetReportTool, GetStaffTool, GetHotelSettingsTool | ~480 |

**Rationale**: `core` holds what nearly every turn needs to find a record by name or code,
plus the knowledge search the instructions require before acting (~130 tokens, cheaper than a
second classification mistake). Splitting reads from writes was rejected: "check in Ahmed"
needs both. The largest group (`reservations_stays`) still cuts a reservations turn from ~8,500
to ~3,600 tool tokens.

**Alternatives considered**: a group per tool (the classifier would have to name 44 things and
miss more); finer reservation groups (lookups vs changes) — revisit only if the eval shows
reservations turns dominate.

## R6 — The classifier

**Decision**: `AdvisorToolRouterAgent`, `#[UseCheapestModel]`, `#[MaxSteps(1)]`,
`#[Timeout(8)]`, structured output `{ groups: string[], confidence: "high"|"low" }`. Its prompt
lists each group with a one-line description and examples, in English and Arabic; the input is
the last 6 conversation messages (text only, tool calls left out) and the new message. Its
answer is validated as untrusted input, like `TurnSignalClassifier`: an unknown group, a
non-array, a missing confidence or any exception means fall-back.

"Unsure" (spec assumption) is the categorical `confidence: "low"`, not a numeric threshold:
small models are poorly calibrated on numbers, and a two-value answer is easy to test. The
prompt tells the classifier to answer "low" whenever the request is vague, spans more than
three groups or it is unsure.

**Rationale**: matches the existing, tested `TurnSignalClassifier` pattern; one short call
(~500 input tokens) once per message, not per step.

**Alternatives considered**: keyword or embedding routing (no model call, but brittle across
Arabic and English and follow-ups); letting the Advisor ask for more tools mid-turn (an extra
round trip, ruled out by the spec).

## R7 — What decides the final tool list

**Decision**: `AdvisorToolRouter::choose()` returns a `ToolChoice`:

1. **A confirmation answer** (the turn is a `Decision`, not a new message): no classifier;
   `core` + the groups of the paused tools (from `AdvisorTurn::pendingPause()`'s tool names)
   + the groups used on the previous turn. The framework re-runs the paused calls, so those
   tools must be offered (FR-011).
2. **A new message**: the classifier's groups + `core` + **sticky** groups (those of every tool
   called on the previous turn) + `reservations_stays` when an image is attached.
3. **Fall-back**: classifier error, timeout, invalid answer or `low` → every tool (`all`).

Grouping happens before `GuardedTool` wraps the entries, so the guard, its permission checks
and the approval flow are identical; an inventory test asserts the chosen list is a subset of
`AdminToolset::for()` for the same user (FR-012).

**Rationale**: sticky groups make follow-ups ("and the next day?", "do the same for 305") work
even when the classifier only sees a fragment, and they keep the previous turn's tool calls in
history matched by tools still declared (R9).

**Alternatives considered**: classifier-only (follow-ups fragile); always adding every group
used in the whole conversation (grows back to all tools in long chats).

## R8 — Can the Concierge reach −15%?

**Finding**: the Concierge's input per step is ~4,550 tokens; instructions ~1,700, tools ~1,300,
the rest conversation and tool results. The knowledge tool is always offered, so its citation
rules stay. Measured candidates: the recommendation-reaction section (~240 tokens), removing
heredoc indentation (~150–200), moving and de-duplicating repeated rules (~100–200). Estimate:
−9% to −13%.

**Decision**: build phases 1–2, then measure. If the Concierge is short of −15%, stop and put
two options to the user: (a) code-chosen Concierge tools (recommendation tools only when the
reaction section applies; cancellation request only when the guest has bookings; request and
booking tools only with a current reservation), which reverses spec FR-016; or (b) lower the
Concierge target. Wording is not cut past what the rules need to hit a number.

**Rationale**: the spec forbids losing rules; guessing which option the user prefers would
change scope.

## R9 — History with tools no longer offered

**Finding**: `RemembersWholeTurns` replays earlier tool calls and results. A previous turn may
have called a tool the current turn does not offer. Whether every provider accepts a
`functionCall` in history for a function not declared this turn is not documented clearly
enough to rely on; it is an open risk.

**Decision**: keep history as is; sticky groups (R7) cover the common case (the previous turn's
tools are re-offered). Verify early in phase 3 with a real-model eval case whose conversation
used a tool two turns back that the current choice leaves out. If the provider rejects it,
add the groups of every tool called in the remembered history window (20 messages) instead of
only the previous turn's.

## R10 — The delete flag

**Decision**: `CancelReservationTool` and `UpdateBookingStatusTool` (only when the new status
is cancelled) accept optional `admin_asked_to_delete: boolean`. When true,
`confirmationSummary()` prefixes the sentence from `lang/{en,ar}/advisor.php`
(`delete_not_possible`, "Deleting is not possible. This cancels it instead:"). `handle()`
ignores the flag. The Advisor's always-on "never delete" rule says to call the cancel tool
with the flag set when the admin asked to delete. `DecideBookingCancellationTool` (approving a
guest's own request) is not a delete path and is unchanged.

**Rationale**: the confirmation is built by the system from the stored record (spec
clarification); a fixed, translated sentence is testable without a model.

## R11 — Recording the tool choice

**Decision**: `AdvisorToolRouter` dispatches `AdvisorToolsChosen($choice)`. A listener calls
`AiRun::noteToolChoice()`, and `AiRun::close()` adds `tool_choice` to the `usage` JSON of the
turn's `ai_run` entry. `TurnCapture` listens to the same event and writes `tool_choice` into
the eval turn record. The classifier's own provider call is logged by `AiCostRecorder` with the
run's capability (`admin_advisor`), so it is already attributed to the turn and summed into the
run's usage.

**Rationale**: no migration, no new screen (clarification Q3); one event serves live and eval.

**Alternatives considered**: a column on `ai_usage_logs` (append-only rows are written by the
provider listener before the choice is validated).

## R12 — Measuring the targets

**Decision**: `eval:compare` adds, per agent, input tokens per turn = (input + cached) ÷ turns,
for both runs, with the % change; the classifier's figures are included in the Advisor's
(they are in the run's `agent` totals already). Cost per run is the existing `cost_usd`. The
case format gains optional `attachments` on a turn (an image path under `evals/fixtures/`) so
a screenshot case can run; `AdvisorDriver` passes it to `AdvisorTurn::handle()`.

**Rationale**: the clarification fixed the target on all input tokens; the harness already
records input and cached separately, so only the figure is new.
