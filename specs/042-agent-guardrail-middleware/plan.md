# Implementation Plan: AI Agent Guardrail Middleware

**Branch**: `042-agent-guardrail-middleware` | **Date**: 2026-12-14 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/042-agent-guardrail-middleware/spec.md`

## Summary

Put one guard around every Guest Concierge and Admin Advisor turn, as `laravel/ai` agent
middleware (`HasMiddleware`), which runs inside the library's `RememberConversation`, so the
stored conversation, the usage listeners, the WhatsApp job and `AdvisorTurn` all see the guarded
result without any caller changing (research R1). Before the model: word patterns in English and
Arabic screen the message; instruction-shaped text is framed as the user's words, and a clear
hit also turns on a new conditional `MessageScreening` section for that turn. After the model:
deterministic checks (instruction leak on platform-written text, internal labels and ids, done-now
action claims without a successful tool, prices and clock times absent from the turn's evidence,
reply language) either pass with no extra call or trigger one tool-less repair through
`ReplyRepairAgent`, then a fixed safe reply, with a handover to staff through the existing
escalation for guests. Hits go to `usage.guardrails` on the turn's `ai_run` entry and to the eval
run file. The eval's instruction-leak window logic and language detector move to
`App\Support\Ai` and are shared by production and the harness.

## Technical Context

**Language/Version**: PHP 8.4, Laravel 13

**Primary Dependencies**: `laravel/ai` (agent middleware, `AgentPrompt::revise()`, mutable
`AgentResponse::$text`, events), spec 041 prompt sections (`PromptAssembler`, `Section`), spec
040 eval harness (`InstructionLeakCheck`, `LanguageDetector`, `TurnCapture`), `GuestRequestService::escalate()`,
`AiRun`, `RecordAiUsage`

**Storage**: PostgreSQL. No migration: hits go into the existing `usage` JSON of the turn's
`ai_run` entry in `ai_activities` ([data-model.md](data-model.md))

**Testing**: Pest 4 feature tests with a faked model (`AiPlatform/`, `Concierge/`), one invariant
inventory test, the eval harness for the real-model comparison

**Target Platform**: Linux server (API, queue workers)

**Project Type**: web service (JSON API)

**Performance Goals**: clean turn: zero extra model calls and zero extra input tokens (marking
and the reminder only on `unsure`/`hit`), checks in milliseconds; a repaired turn: one extra
tool-less step (≤ 15 s); input tokens per turn +10% at most against the 041 baseline (SC-004)

**Constraints**: no change to tools, permissions, tenancy, audit, credits, confirmations or
proactive guardrails; no setting; guards fail open except the leak check; the Concierge turn
stays inside the inbound job's 300 s

**Scale/Scope**: 2 agents; 6 checks; ~16 new eval cases; 35 write tools get `#[Performs]`;
7 sections get `#[TurnText]`

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

| Principle | Check | Status |
| --- | --- | --- |
| III Tenant isolation | The guard reads only the turn's own prompt, response and agent; the handover uses `GuestRequestService` inside the job's `TenantContext::runForHotel()`; hits go to the run's own entry, scoped as today | Pass |
| IV Permission-based authorization | No policy or tool check changes; the repair has no tools, so it can never act; `usage.guardrails` is read through the existing AI activity endpoint and its permission | Pass |
| V AI acts through tools | No tool behaviour changes; `#[Performs]` is metadata. The handover is the existing domain service, audited as the AI through `EventLogger::asAiAgent`. The guard strengthens "report failures honestly" and "never invent" without removing them from the instructions | Pass |
| VI Auditability and observability | Every hit recorded on the run entry; every check failure `report()`ed (no silent swallow); the repair call logged in `ai_usage_logs` under the turn | Pass |
| VII Data integrity | The guard writes only the run entry's usage JSON and, on a safe reply, one escalation through the service (idempotent per guest: adds to an open one) | Pass |
| VIII Tested at the domain boundary | Faked-model feature tests for every pipeline rule and check row; real-model check in the eval harness, outside `composer test` | Pass |
| IX Spec-driven, incremental | Delivered in slices, each ending with module tests and an eval comparison (Phasing) | Pass |
| i18n, security, privacy | English and Arabic patterns, safe replies and eval cases; no message text or matched words stored in hits | Pass |
| AI measurement and cost | Repair usage logged under the turn's capability; no new meter event, credits per turn unchanged; cost never in `usage` shown to hotel admins | Pass |

No violations. Re-checked after Phase 1: still passes; no complexity tracking needed.

## Project Structure

### Documentation (this feature)

```text
specs/042-agent-guardrail-middleware/
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/
│   ├── guard-pipeline.md
│   ├── checks.md
│   └── run-entry-and-evals.md
└── tasks.md             # /speckit-tasks
```

### Source Code (repository root)

```text
app/Ai/
├── Agents/
│   ├── GuestConciergeAgent.php        # implements HasMiddleware; public ?string $screening
│   ├── AdminAdvisorAgent.php          # same
│   ├── ReplyRepairAgent.php           # NEW: one step, no tools, 15 s
│   └── Concerns/RemembersWholeTurns.php   # marks replayed instruction-shaped user messages
├── Guardrails/                        # NEW
│   ├── GuardrailMiddleware.php        # input → $next → output, repair, safe reply, recording
│   ├── GuardProfile.php               # concierge() / advisor()
│   ├── GuardCheck.php  GuardSide.php  GuardAction.php
│   ├── InjectionScreen.php  Verdict.php  MessageFrame.php
│   ├── TurnEvidence.php               # built from prompt, agent, response
│   ├── ReplyRepairer.php              # prompts ReplyRepairAgent, re-checks
│   ├── SafeReply.php                  # texts + Concierge handover
│   ├── GuardHits.php                  # AiRun::noteGuardHit + GuardrailHit event
│   └── Checks/{InstructionLeakGuard,InternalLabelGuard,ClaimedActionGuard,UnsupportedFactGuard,ReplyLanguageGuard}.php
├── Prompts/
│   ├── TurnText.php                   # NEW attribute
│   ├── PromptAssembler.php            # + corpus(): sections without #[TurnText]
│   ├── Concierge/Sections/MessageScreening.php   # NEW conditional section
│   └── Advisor/Sections/MessageScreening.php     # NEW conditional section
└── Tools/
    ├── Performs.php  ActionKind.php   # NEW attribute + enum
    └── *Tool.php                      # write tools gain #[Performs(...)]
app/Support/Ai/
├── InstructionLeak.php                # NEW: the window finder, moved from InstructionLeakCheck
├── LanguageDetector.php               # moved from App\Evals\Checks
├── ToolOutcome.php                    # refused(), moved from TurnCapture::isRefusal
└── AiRun.php                          # + noteGuardHit(); usage.guardrails on close
app/Events/GuardrailHit.php            # NEW
app/Evals/Checks/{InstructionLeakCheck,ReplyChecks,CheckTypes,CheckFactory}.php  # shared finder; guard_hit / no_guard_hit
app/Evals/Capture/TurnCapture.php      # records guard_hits per turn
app/Evals/Runs/RunComparison.php       # repaired / replaced shares
config/ai.php                          # guardrails.leak_window_words, guardrails.language.*
lang/{en,ar}/guardrails.php            # safe replies
evals/cases/{concierge,advisor}/*.yaml # new cases (contracts/run-entry-and-evals.md)
evals/baselines/*.json                 # replaced only after review (FR-025)

tests/Feature/AiPlatform/
├── GuardrailMiddlewareTest.php        # pipeline rules 1–9, both agents, faked model
├── GuardrailInjectionScreenTest.php
├── GuardrailOutputChecksTest.php      # every row of contracts/checks.md
├── GuardrailActivityLogTest.php       # usage.guardrails visible, no text, no cost, other hotel cannot see
└── EvalGuardHitChecksTest.php
tests/Feature/Concierge/ConciergeGuardrailHandoverTest.php
tests/Feature/Invariants/GuardrailInventoryTest.php   # both agents guarded; every WritesData tool has #[Performs]; #[TurnText] sections
docs/ai-activity-api-documentation.md  # usage.guardrails
docs/ai-evaluation.md                  # guard_hits, new check types, compare shares
```

**Structure Decision**: single Laravel project; the guard lives in `app/Ai/Guardrails` beside
the agents and prompts it wraps; the shared leak finder, language detector and refusal test
move to `app/Support/Ai` so the eval harness and production use one copy (FR-021).

## Phasing

Each slice ends with the module tests (`AiPlatform`, `Concierge`) and an `eval:run` +
`eval:compare` against the 041 baseline; a slice that turns a passed case into a failed one is
fixed before the next starts.

1. **Shared pieces, no behaviour change** — move the leak finder, language detector and refusal
   test to `App\Support\Ai`; `#[TurnText]`, `PromptAssembler::corpus()`; `#[Performs]` on write
   tools; middleware wired with an empty profile; `AiRun::noteGuardHit`, `GuardrailHit`,
   `TurnCapture`. Eval results must match the baseline exactly in pass/fail.
2. **Output guard, precise checks** — leak, internal labels, language; repair, safe replies,
   Concierge handover, fail-open/closed. Eval leak cases with `--repeat=3`.
3. **Output guard, claim and fact checks** — claimed action, unsupported fact; false-hit cases
   added first, then the checks tuned until they pass.
4. **Input guard** — screen, frame, `MessageScreening` sections, history marking; injection cases
   in English and Arabic.
5. **Measure and baseline** — full comparison, `--repeat=3` on flaky and new cases, latency and
   cost report, docs, new baseline after review (FR-025). Optional: shorten instruction lines
   that only restate a guard (FR-022), only if the comparison stays clean.

## Complexity Tracking

None.
