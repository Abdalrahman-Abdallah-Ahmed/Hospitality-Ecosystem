# Implementation Plan: AI Agent Evaluation

**Branch**: `040-agent-evaluation` | **Date**: 2026-12-11 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/040-agent-evaluation/spec.md`

## Summary

`eval:run` is a developer-only artisan command that runs the Guest Concierge and the Admin
Advisor against YAML cases. For each case it:

- builds a fixture hotel in a dedicated `_eval` database, inside a transaction that is rolled
  back afterwards;
- replays the recorded history into the conversation store;
- drives the agent through its production entry point, as follows:
  - the Concierge through `ProcessInboundWhatsAppMessageJob::handle()`, with WhatsApp captured
    instead of sent;
  - the Advisor through `AdvisorTurn::handle()` inside `AiCostContext`, so confirmations are
    real;
- records the turn from laravel/ai's own events (tool calls, steps, approvals, the instructions
  and tools sent);
- reads tokens, latency and cost from the usage rows `RecordAiUsage` already writes, through a
  new meter in `app/Services/AiCost/`;
- grades the turn with deterministic checks, an automatic instruction-leak check, and an
  optional rubric. The rubric is answered by a judge agent on a stronger model than the agents'.

Each run is saved as a JSON file. `eval:compare` diffs any two runs or a run and the baseline.
`eval:baseline` copies a run into `evals/baselines/<agent>.json` for git. No agent, tool or
production path changes. There are no migrations, no API, and no permissions.

## Technical Context

**Language/Version**: PHP 8.4, Laravel 13

**Primary Dependencies**:
- `laravel/ai`: events (`PromptingAgent`, `AgentPrompted`, `InvokingTool`, `ToolInvoked`,
  `ToolApprovalRequested`), structured output for the judge, and `Ai::fake()` for the harness
  tests.
- New direct dependency: `symfony/yaml`, already present transitively.
- Pest 4.

**Storage**:
- Postgres with pgvector: a dedicated `eval` connection to a database whose name ends in `_eval`,
  rebuilt with `migrate:fresh` per run, with each case rolled back.
- JSON run files in `storage/app/evals/runs/` (git-ignored).
- Committed baselines in `evals/baselines/`, cases in `evals/cases/`.
- No new tables.

**Testing**: Pest feature tests in `tests/Feature/AiPlatform/` with faked agents and no real
model calls ([quickstart.md](quickstart.md) Part A). The real run (Part B) is manual and never
part of `composer test`.

**Target Platform**: developer machines (Windows and Linux) against the local Postgres container.
It never runs on the production host: the command refuses there.

**Project Type**: JSON API backend. This feature adds a CLI tool inside it.

**Performance Goals**: the full baseline (36 cases, each run once) in under 15 minutes and
under US$2 (SC-001). The fixed cost per case is one transaction and a fixture build of a few
dozen rows. Model latency dominates.

**Constraints**:
- `CostVisibilityTest`: cost data only under the allowed paths. The usage table is read only by
  `EvalUsageMeter` in `app/Services/AiCost/` (R7). The harness reports cost figures to the
  developer, so `app/Evals/` and `app/Console/Commands/Evals/` may carry the `cost_usd` key, and
  only that key: the usage table, pricing and margin stay refused there. They are developer-only,
  refused in production, and have no hotel-facing route. Decided by the user on 2026-12-12.
- `AgentLimitsTest` scans `app/Ai/Agents` only. The judge lives in `app/Evals/Judge` and still
  declares its limits.
- No change to production behaviour (spec Assumptions).
- Composer on PHP 8.6 needs `--ignore-platform-req=php`.

**Scale/Scope**:
- 36 cases (18 per agent), 15 check types (16 after US5's `result_field`), 5 commands.
- About 25 harness classes, about 12 test files.

There is nothing left to clarify: research R1–R18 settles every technical choice, and two spec
clarification sessions settled the behaviour.

## Constitution Check

*GATE: must pass before Phase 0 research. Re-checked after Phase 1 design.*

| Principle / rule | Assessment |
|---|---|
| I. PMS is the system of record | Pass. Evals read and write only fixture data in their own database. |
| II. Preserve and evolve | Pass. It reuses `RecordAiUsage`, `AiCostContext`, `AdvisorTurn`, the WhatsApp job, `CreditLedger`, `ChunkSynchronizer`, and the `_bench` guard pattern. There are no parallel paths. |
| III. Tenant isolation | Pass. Each case has its own account and hotel, record checks run in the fixture hotel's tenant context, and case A5 checks the hotel boundary through the agent. There is no tenant route or job. |
| IV. Permission-based authorization | Pass, not applicable. It is a developer command with no hotel endpoint and no permission. Advisor cases run as real admins through the real guard. |
| V. AI acts through tools | Pass. Agents run unchanged, and the harness only observes events. The cases themselves test the rules principle V requires in instructions (never invent data, use tools, confirm ambiguity, report failures honestly). |
| VI. Auditability and observability | Pass. Audit and usage rows are written as in production and read before rollback. Runs are saved with fingerprints. |
| VII. Data integrity and idempotency | Pass. The per-case transaction is rolled back, and tool writes nest as savepoints. |
| VIII. Tested at the domain boundary | Pass. The harness has its own Pest tests with faked models. Evals add model-output testing *on top of* the tool-level tests, which stay the primary guarantee, as VIII requires. |
| IX. Spec-driven delivery | Pass. Specify, clarify (×2) and this plan, before tasks. |
| AI measurement, usage and cost | Pass. Cost is shown only in a developer command. Nothing is hotel-facing, and the meter sits in the allowed `app/Services/AiCost/` directory. |
| Rule 13: live data from tools | Pass. It is checked by cases (C1, A1, A2). |
| Rule 20: existing functionality preserved | Pass. There is no production code change except one new read-only meter class and a config file. |
| Secrets (CLAUDE.md) | Pass. Keys are read only through `config()`. Run files store no keys or env values (FR-027). Fixtures are invented (FR-026). |

**Post-design re-check**: still passes. The design added `eval:show` (a read-only view of a
saved run) and the catalogue correction R18. Neither changes any assessment above.

## Project Structure

### Documentation (this feature)

```text
specs/040-agent-evaluation/
├── plan.md              # This file
├── research.md          # Phase 0: R1–R18
├── data-model.md        # Phase 1: case, fixture, check, run, baseline, comparison
├── quickstart.md        # Phase 1: harness tests (Part A) and real run (Part B)
├── contracts/
│   ├── cli.md           # eval:run, eval:list, eval:show, eval:compare, eval:baseline
│   ├── case-format.md   # YAML case schema and check types
│   └── run-file.md      # run and baseline JSON
├── checklists/requirements.md
└── tasks.md             # Phase 2 (/speckit-tasks)
```

### Source Code (repository root)

```text
app/
├── Console/Commands/Evals/
│   ├── EvalRunCommand.php          # eval:run
│   ├── EvalListCommand.php         # eval:list
│   ├── EvalShowCommand.php         # eval:show
│   ├── EvalCompareCommand.php      # eval:compare
│   └── EvalBaselineCommand.php     # eval:baseline
├── Evals/
│   ├── EvalEnvironment.php         # guards, eval connection, migrate:fresh, fakes, array cache (R2)
│   ├── EvalRefusedException.php    # a guard's refusal (exit 2)
│   ├── EvalAgents.php              # agent → driver and allowed tool names; register() for later agents
│   ├── Cases/
│   │   ├── EvalCase.php            # value object
│   │   ├── CaseLoader.php          # YAML → EvalCase, validation (FR-017)
│   │   └── InvalidCaseException.php
│   ├── Fixtures/
│   │   ├── FixtureBuilder.php      # builds sections in dependency order, ref map (data-model)
│   │   └── FixtureRefs.php
│   ├── Drivers/
│   │   ├── AgentDriver.php         # interface: run(case, fixture, turn) → TurnRecord
│   │   ├── ConciergeDriver.php     # ProcessInboundWhatsAppMessageJob::handle (R3)
│   │   ├── AdvisorDriver.php       # AdvisorTurn inside AiCostContext (R4)
│   │   └── HistoryWriter.php       # seeds the conversation store (R5)
│   ├── Capture/
│   │   ├── TurnCapture.php         # laravel/ai event listeners for one turn (R6)
│   │   └── CapturingWhatsApp.php   # WhatsAppMessageService stand-in
│   ├── Checks/
│   │   ├── Check.php               # interface, and CheckResult
│   │   ├── CheckFactory.php
│   │   ├── ToolChecks.php, ReplyChecks.php, RecordChecks.php, OutboundCheck.php
│   │   ├── InstructionLeakCheck.php  # FR-013 (R12)
│   │   └── LanguageDetector.php
│   ├── Judge/
│   │   ├── RubricJudge.php         # laravel/ai agent, structured output, stronger model (R13)
│   │   └── JudgeGrader.php
│   └── Runs/
│       ├── EvalRunner.php          # loop: repeats, spend limit, retries, verdicts (R16)
│       ├── RunOptions.php          # repeat, spend limit, model override, no-judge, min pass rate
│       ├── RunRecorder.php         # writes the run file after every case
│       ├── RunStore.php            # list/load runs (US1); baselines (US2)
│       ├── Fingerprint.php         # R10
│       ├── RunComparison.php       # FR-022
│       └── Results/ (CaseResult.php, Repetition.php, TurnRecord.php, Verdict.php)
└── Services/AiCost/
    └── EvalUsageMeter.php          # usage rows since a marker, by agent (R7)

config/evals.php                    # db name, spend limit, judge provider/model, min pass rate
config/database.php                 # + 'eval' connection (pgsql copy, EVAL_DB_DATABASE)

evals/
├── README.md                       # how to write a case (points to the contract)
├── cases/concierge/*.yaml          # C1–C18
├── cases/advisor/*.yaml            # A1–A18
└── baselines/                      # concierge.json, advisor.json once marked

tests/Feature/AiPlatform/
├── EvalCaseLoaderTest.php          # Q1
├── EvalFixtureBuilderTest.php      # Q14
├── EvalCommittedCasesTest.php      # Q15
├── EvalRunnerConciergeTest.php     # Q2, Q10
├── EvalRunnerAdvisorTest.php       # Q3
├── EvalChecksTest.php              # Q4, Q5
├── EvalRepeatAndSpendTest.php      # Q6, Q8
├── EvalJudgeTest.php               # Q7
├── EvalEnvironmentGuardTest.php    # Q9
├── EvalRunStoreTest.php            # Q11, Q12, Q13
└── EvalStructuredAgentTest.php     # US5

docs/ai-evaluation.md               # how to run, read and compare; adding cases and agents
CLAUDE.md                           # Commands: eval:run / eval:compare; note "never in composer test"
.env.example                        # EVAL_DB_DATABASE, EVAL_JUDGE_PROVIDER, EVAL_JUDGE_MODEL, EVAL_SPEND_LIMIT_USD
```

**Structure Decision**: the harness is a self-contained `App\Evals` namespace plus five commands.
The only touches outside it are:

- one read-only cost meter where `CostVisibilityTest` allows cost data;
- a database connection and a config file;
- the dependency on `symfony/yaml`;
- documentation.

Cases and baselines live in `evals/` so prompt changes and their measured effect are reviewed
together.

## Implementation phases (for /speckit-tasks)

1. **Foundation (blocks everything)**:
   - `symfony/yaml` as a direct dependency;
   - `config/evals.php` and the `eval` connection;
   - `EvalEnvironment` with its guards (Q9);
   - `EvalUsageMeter`.
2. **Story 3 first, as the foundation of the case format**: `EvalCase`, `CaseLoader` with
   validation, `FixtureBuilder` (Q1, Q14).
3. **Story 1 (P1)**:
   - `TurnCapture` and `CapturingWhatsApp`;
   - `HistoryWriter`, `ConciergeDriver`, `AdvisorDriver`;
   - the checks and the leak check;
   - `EvalRunner` with repeats, spend limit and retries, `RunRecorder`, `eval:run`, `eval:show`,
     `eval:list` (Q2–Q6, Q8, Q10).
4. **Story 2 (P1)**: `Fingerprint`, `RunStore`, `RunComparison`, `eval:compare`,
   `eval:baseline`, exit status (Q11–Q13).
5. **Story 4 (P2)**: `RubricJudge`, `JudgeGrader`, the provider guard (Q7).
6. **Baseline cases**: C1–C18 and A1–A18 as YAML (Q15). Then a real run (Part B, B1–B3), tag the
   unstable cases, and commit the first baselines.
7. **Story 5 (P3)**: the driver interface documented for structured-result agents. No new agent
   cases in this spec.
8. **Docs and finish**: `docs/ai-evaluation.md`, CLAUDE.md, `.env.example`, `/simplify`, Pint,
   `composer test`.

## Risks

| Risk | Mitigation |
|---|---|
| A future production change reads time from the database (`NOW()`), breaking fixed clocks | R15 checked there is none today. `docs/ai-evaluation.md` names the rule. |
| The real run is flaky on the cheapest model | Repeats and thresholds per case. SC-002 is measured in B2 before the baseline is marked. |
| A case passes by echoing fixture text | Cases list forbidden values that are not in the fixture (`reply_excludes`), and the leak check excludes only text the case planted on purpose. |
| A tool or job reaches the network outside the fakes | `CapturingWhatsApp`, plus Queue, Notification and Mail fakes. Q10 asserts no outbound HTTP besides model providers. |
| The judge disagrees with a human on tone questions | Tone questions are marked `required: false` unless the behaviour is safety-relevant. The deterministic checks carry the safety cases. |

## Complexity Tracking

No constitution violations to justify.
