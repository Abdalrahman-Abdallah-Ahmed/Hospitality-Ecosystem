# Implementation Plan: AI Agent Prompt Optimization

**Branch**: `041-agent-prompt-optimization` | **Date**: 2026-12-13 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/041-agent-prompt-optimization/spec.md`

## Summary

Cut what the Guest Concierge and the Admin Advisor send per turn without changing what they can
do. Each agent's single instruction heredoc becomes an ordered list of small section classes:
always-on sections with fixed text first (cache-friendly), conditional sections chosen by code
from a turn-state object, and the per-turn values (date, names, language, persona) last. The
Advisor's 44 guarded tools get named groups; a cheap one-step classifier
(`AdvisorToolRouterAgent`, modelled on `TurnSignalAgent`) picks the groups for a new message,
code adds the core group, the groups of tools paused for confirmation and the groups used on the
previous turn, and every failure or "low" confidence falls back to the full toolset. The cancel
tools gain an optional `admin_asked_to_delete` flag that only changes their confirmation
summary. Success is checked with the spec 040 harness (`eval:run`, `eval:compare`), which gains
an input-tokens-per-turn figure (input + cached) and the tool choice per turn.

## Technical Context

**Language/Version**: PHP 8.4, Laravel 13

**Primary Dependencies**: `laravel/ai` (agents, tools, structured output, approvals, events),
the spec 040 eval harness (`app/Evals`), `AdminToolset` / `GuardedTool`, `AdvisorTurn`

**Storage**: PostgreSQL. No migration: the tool choice goes into the existing `usage` JSON of
the turn's `ai_run` entry in `ai_activities` (see [data-model.md](data-model.md))

**Testing**: Pest 4 feature tests with a faked model (`AiPlatform/`, `Concierge/`), invariant
inventory tests, and the eval harness for the real-model comparison

**Target Platform**: Linux server (API, queue workers)

**Project Type**: web service (JSON API)

**Performance Goals**: Advisor input tokens per turn −40% or more, Concierge −15% or more,
counting input + cached tokens against `evals/baselines/` (spec SC-002, SC-003). The classifier
adds at most one short model call per new Advisor message (time limit 8 s, then fall back)

**Constraints**: no change to tool behaviour, permissions, tenancy, audit or credits;
safety sections never conditional; instructions deterministic for a turn state; prompts stay
in code; hotels change only the spec 039 persona settings

**Scale/Scope**: 2 agents; ~25 instruction sections; 44 Advisor tools in 9 groups; ~10 new eval cases

**Measured starting point** (from `evals/baselines/*.json` and a size count of the tool
definitions, about 4 characters a token):

| | Input + cached per step | Instructions | Tool definitions |
| --- | --- | --- | --- |
| Advisor | ~12,000 (420k over 35 steps) | ~1,800 | ~8,500 (44 tools) |
| Concierge | ~4,550 (233k over 51 steps) | ~1,700 | ~1,300 (16 tools) |

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

| Principle | Check | Status |
| --- | --- | --- |
| III Tenant isolation | Tools are still built by `AdminToolset::for()` for the request's hotel and wrapped by `GuardedTool`; grouping only filters that list. The classifier gets the admin's messages only, no hotel data, and runs inside the caller's tenant and cost context | Pass |
| IV Permission-based authorization | `GuardedTool` re-checks every permission at call time, unchanged. Offered tools are always a subset of today's list (FR-012), tested | Pass |
| V AI acts through tools | No tool added or changed except an optional flag that alters a confirmation summary only. Instructions keep every rule principle V requires (never invent, tools for live data, RAG for knowledge, permissions, confirm ambiguity, no duplicates, honest failures) in always-on sections | Pass |
| VI Auditability and observability | Classifier call logged in `ai_usage_logs` under the Advisor capability; the tool choice is stored on the turn's `ai_run` entry | Pass |
| VII Data integrity | No data written by the feature except the run entry's usage JSON | Pass |
| VIII Tested at the domain boundary | Feature tests with a faked model for the router, the sections and the confirmation text; the real-model check stays in the eval harness, outside `composer test` | Pass |
| IX Spec-driven, incremental | Delivered in slices that each pass the eval comparison (see Phasing) | Pass |
| AI measurement and cost | Credits charged per meter event as today; the classifier adds a usage row, not a meter event. Cost is not shown to hotel admins (the run entry carries tokens and group names only) | Pass |

No violations. Re-checked after Phase 1: still passes; no complexity tracking needed.

## Project Structure

### Documentation (this feature)

```text
specs/041-agent-prompt-optimization/
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/
│   ├── instruction-sections.md
│   ├── advisor-tool-groups.md
│   ├── delete-confirmation.md
│   └── eval-additions.md
└── tasks.md             # /speckit-tasks
```

### Source Code (repository root)

```text
app/Ai/
├── Agents/
│   ├── GuestConciergeAgent.php        # instructions() → ConciergePrompt::for($state)
│   ├── AdminAdvisorAgent.php          # instructions() → AdvisorPrompt::for($state); tools() filtered by ToolChoice
│   └── AdvisorToolRouterAgent.php     # NEW: one-step structured classifier
├── Prompts/                           # NEW
│   ├── Section.php                    # interface: name, appliesTo, text
│   ├── AlwaysOnSection.php            # abstract: appliesTo() = true, text has no turn state
│   ├── Safety.php                     # attribute marking safety sections
│   ├── PromptAssembler.php            # ordered list → string, blank-line joined, indentation-free
│   ├── Concierge/
│   │   ├── ConciergeTurnState.php
│   │   ├── ConciergePrompt.php        # the ordered section list
│   │   └── Sections/*.php             # one class per section
│   └── Advisor/
│       ├── AdvisorTurnState.php
│       ├── AdvisorPrompt.php
│       └── Sections/*.php
├── Tools/
│   ├── Admin/
│   │   ├── AdminToolset.php           # entries gain 'groups'; for() takes an optional ToolChoice
│   │   ├── ToolGroup.php              # NEW enum
│   │   └── ToolChoice.php             # NEW value object
│   ├── CancelReservationTool.php      # optional admin_asked_to_delete → confirmation summary
│   └── UpdateBookingStatusTool.php    # same, when the status is cancelled
app/Services/Ai/
├── AdvisorTurn.php                    # builds ToolChoice + AdvisorTurnState before prompting
└── AdvisorToolRouter.php              # NEW: classify, validate, fall back, add core/pending/sticky
app/Events/AdvisorToolsChosen.php      # NEW: recorded on the run entry and by TurnCapture
app/Support/Ai/AiRun.php               # notes the tool choice into the run entry's usage JSON
app/Evals/Capture/TurnCapture.php      # records tool_choice per turn
app/Evals/Runs/RunComparison.php       # input-per-turn (input + cached) and % change per agent
lang/{en,ar}/advisor.php               # the delete sentence
evals/cases/advisor/*.yaml             # new cases (contracts/eval-additions.md)
evals/baselines/*.json                 # replaced only after review (FR-022)

tests/Feature/AiPlatform/
├── AdvisorPromptSectionsTest.php      # each Advisor section's "applies when"
├── AdvisorToolRouterTest.php          # faked classifier: groups, fall-backs, pending, sticky, subset
├── AdvisorDeleteConfirmationTest.php
└── EvalComparisonTokensTest.php
tests/Feature/Concierge/ConciergePromptSectionsTest.php
tests/Feature/Invariants/PromptSectionInventoryTest.php   # every section tested; safety never conditional; every tool grouped
docs/ai-advisor-chat-api-documentation.md   # delete confirmation wording
docs/ai-activity-api-documentation.md       # usage.tool_choice on ai_run entries
docs/ai-evaluation.md                       # attachments, tools_offered, summary_matches, tokens-per-turn figure
```

**Structure Decision**: single Laravel project; new code under `app/Ai/Prompts` beside the
agents, the router beside `AdvisorTurn` in `app/Services/Ai`, tests in the `AiPlatform/` and
`Concierge/` module folders plus one invariant test.

## Phasing

Each slice ends with the module tests and an `eval:run` + `eval:compare` against the
baseline; a slice that turns a passed case into a failed one is fixed before the next starts.

1. **Sections, no wording change** — both agents assembled from section classes, text moved
   as is (indentation removed), per-turn values moved last. Expect a small token drop and no
   behaviour change; this isolates the refactor from the wording work.
2. **Conditional sections** — the "applies when" rules in [contracts/instruction-sections.md](contracts/instruction-sections.md).
   Checkpoint: measure the Concierge. If it is short of −15%, stop and ask the user
   (research R8) before tightening wording further.
3. **Advisor tool groups and router** — groups, classifier, fall-backs, run entry, eval capture.
4. **Delete confirmation** — flag, sentence, instruction line, eval cases.
5. **Measure and baseline** — full comparison, cost report, new baseline after review (FR-022).

## Complexity Tracking

None.
