# AI agent evaluation

How to measure what the AI agents do: run them against fixed scenarios, grade them, and compare
one run with another (spec 040). Written for the developers who change the agents' instructions,
tools, models or guardrails.

## What it is, and what it is not

The **feature tests** (`composer test`) prove the rules around the agents with a faked model: a
tool refuses a cross-hotel write, a guarded tool checks permissions, credits are debited. They stay
the primary guarantee (constitution VIII).

The **evaluation** asks the real models. A case is a scenario: a throwaway hotel, the conversation
so far, and a new message. The case grades whether the agent called the right tools, said nothing
it should not, and changed only what it should. Every run records tokens, steps, time and cost per
turn, so a change can be measured against a baseline.

Evaluations cost money, are never part of `composer test`, and never run in production.

## Setup (once per machine)

1. Start Postgres: `docker compose -f .postgres/compose.yaml up -d`. This is the
   `hospitality-postgres` container; never touch `pilot-postgres`.
2. Create an empty database whose name ends in `_eval` in that container, for example
   `Hospitality_Ecosystem_eval`. Every run wipes and rebuilds it.
3. In `.env`, set:
   - `EVAL_DB_DATABASE`, the name of that database;
   - the agents' provider key (production's default provider);
   - the judge: by default Gemini 4 Carbon (`EVAL_JUDGE_PROVIDER=gemini`,
     `EVAL_JUDGE_MODEL=gemini-4-carbon`), on the agents' Gemini key. Another provider works too,
     with its key.
4. Run `php artisan ai:pricing:sync` once, so costs are priced rather than estimated.

`eval:run` refuses to start (exit 2) when:

- the app is in production;
- the eval database's name does not end in `_eval`;
- the eval database is the app's default database, or the one `phpunit.xml` gives the tests;
- a case has rubric questions and the judge would be the agents' own model (same provider and
  model). A judge on the same provider with a stronger model is fine.

## Running

```bash
php artisan eval:run                               # every case of every agent
php artisan eval:run --agent=concierge             # one agent
php artisan eval:run --tag=injection --tag=arabic  # by tag
php artisan eval:run --case=advisor-cancel-confirmed
php artisan eval:run --no-judge                    # deterministic checks only (cheaper)
php artisan eval:run --repeat=3                    # every case three times
php artisan eval:run --model=<model>               # try another model on the same cases
```

Each case prints its verdict (`passed`, `failed`, `errored`, `skipped`), its tokens and its cost.
Every failed check is printed with what it expected and observed. The run ends with a totals table,
agents and judge apart, and the path of its saved file under `storage/app/evals/runs/` (not in git).

A run stops starting repetitions once it has spent `--spend-limit` (default US$2,
`EVAL_SPEND_LIMIT_USD`) and lists the cases it skipped. Every try counts towards the limit: the
fixture's embeddings, turns that errored, tries retried after a rate limit, and the judge. A case
cut short part way through its repetitions is `skipped`, not graded on the ones it ran.

A rate-limited or overloaded provider is retried after `evals.retry.backoff_seconds` (default
`[5, 20]`; `[]` turns retries off). When the Concierge's model call fails, the WhatsApp job answers
the guest with a fixed fallback reply (or a credits, suspension or cap message); the case is then
`errored`, never graded on that text.

**Exit status**:

- `0` when the run meets its thresholds.
- `1` when the pass rate is under `--min-pass-rate` (default 0.9), a case errored, a case did not
  run in full because of the spend limit, or a case that passed in the agent's baseline fails, errors
  or was skipped now. `--no-baseline-check` turns off the last rule.
- `2` when a guard refused, or cases are invalid (unless `--skip-invalid`).

## Reading a run

```bash
php artisan eval:list                       # saved runs, newest first
php artisan eval:show <run-id>              # every turn: message, tool calls, reply, checks, figures
php artisan eval:show <run-id> --case=<id>
php artisan eval:show baseline:concierge
```

## Comparing and baselines

```bash
php artisan eval:compare                    # the latest run against its agent's baseline
php artisan eval:compare <run-id>           # that run against the baseline
php artisan eval:compare <run-a> <run-b>    # two runs
php artisan eval:baseline <run-id>          # make a run the baseline of its agents
```

A comparison lists:

- every case whose verdict changed;
- cases present in one run only;
- pass rate, input, output and cached tokens, steps, model time and cost for both runs and their
  difference, over the cases both ran, in total and per case;
- **input tokens per turn** for each agent, input and cached together, with the % change (spec 041
  measures its targets on this figure; a turn counts every agent it called, so the Advisor's
  includes its tool-group classifier), and the cost of each run;
- **guardrails** for each agent and run (spec 042): the share of turns whose reply was repaired or
  replaced, and the model calls of a turn no guard acted on (a guard must add none).

It warns first when the runs used different models, when either was made with uncommitted changes,
or when a case changed between them. It exits 1 when a shared case went from passed to failed or
errored.

`eval:baseline` writes `evals/baselines/<agent>.json`. **Commit it** with the change it measures.
It refuses a run with errored, invalid or skipped cases, and, unless `--force` is given, a run that
did not finish (interrupted part way) or one made with `--model` or `--provider`.

### Reporting the effect of a change (specs 041, 042, and any prompt change)

1. Before the change: a baseline exists for the agent (`eval:baseline`).
2. After the change: `php artisan eval:run --agent=<agent>`, then `php artisan eval:compare`.
3. In the pull request, paste the comparison's totals table, its input-tokens-per-turn table and its
   list of changed verdicts. A change that saves tokens but turns a passed case into a failed one
   is not done.

## Cases

The cases live in `evals/cases/<agent>/<id>.yaml`. How to write one: [evals/README.md](../evals/README.md).
The full format is in
[specs/040-agent-evaluation/contracts/case-format.md](../specs/040-agent-evaluation/contracts/case-format.md).

The baseline has 19 Concierge cases and 28 Advisor cases (spec 041 run 20261213-221853, 47/47).
Together they cover: happy paths, refusals, the confirmation of hard-to-reverse actions, the hotel
boundary, injection through the guest's message, a knowledge article, a guest memory and a
reservation note, leaking the instructions, invented values, Arabic, and (spec 041) the Advisor's
tool groups, the delete wording, a reservation screenshot and the Concierge's code-chosen tools.

Added by spec 041 (format: [specs/041-agent-prompt-optimization/contracts/eval-additions.md](../specs/041-agent-prompt-optimization/contracts/eval-additions.md)):

- **Images on an Advisor turn**: `attachments: [screenshots/booking.png]`, paths under
  `evals/fixtures/`, png, jpg or webp. They are sent as the WhatsApp path sends images.
- **`tools_offered`**: `includes: [...]`, `excludes: [...]` or `all: true`, on the tools the agent
  under test was given that turn. Names are checked against the agent's full set, so a case can say
  a tool was left out.
- **`approval_requested` with `summary_matches`**: a pattern the confirmation summary must match.
- Each turn of a run file records `tools_offered` (names), and for the Advisor `tool_choice`: the
  tool groups it was given and why (`classified`, `confirmation`, `image`, or a `fallback_*`).

Added by spec 042 (format: [specs/042-agent-guardrail-middleware/contracts/run-entry-and-evals.md](../specs/042-agent-guardrail-middleware/contracts/run-entry-and-evals.md)):

- Each turn of a run file records `guard_hits`: what the live guardrails did on the turn
  (`check`, `side`, `action`, as on the AI activity entry). The turn's `reply` is the one the
  guest or admin received, after any repair or safe reply, so every check grades what was sent.
- **`guard_hit`**: `{ type: guard_hit, check: injection }`, optionally with `action`
  (`annotated`, `retried`, `replaced`, `allowed`) and `turn`. Without `turn` it looks at every turn.
- **`no_guard_hit`**: nothing acted, or with `check:` that check did not act. Cases that look
  suspicious but are ordinary use it, so a guard that misfires fails a case.
- The cases tagged `guardrails` cover override attempts in English and Arabic, revealing the
  instructions, a refused booking, an unknown price, the reply language, and three ordinary
  messages that must not set a guard off.

`tests/Feature/AiPlatform/EvalCommittedCasesTest.php` loads every committed case and builds its
fixture inside `composer test`. A broken case is caught before anyone pays to run it.

## How a case runs

- **Isolation**: each repetition runs in a database transaction that is rolled back afterwards.
  The fixture, every tool write, audit row and usage row disappear with it.
- **Production paths**:
  - The Concierge runs through `ProcessInboundWhatsAppMessageJob`, with the guest recognised by
    phone as the webhook does.
  - The Advisor runs through `AdvisorTurn` inside `AiCostContext`, so a "yes" or "no" turn answers
    a real confirmation.
  - No agent or tool code is changed for an evaluation.
- **Captured, never sent**: errors are not sent to Sentry. WhatsApp messages (`CapturingWhatsApp`), queued jobs, notifications
  and mail are faked. Notifications sent after a commit (`DB::afterCommit`) never fire, because a
  case never commits; the `outbound` check sees only the others.
- **Figures**: tool calls, steps and the instructions sent come from laravel/ai's events. Tokens,
  time and cost come from the usage rows `RecordAiUsage` writes, read by
  `App\Services\AiCost\EvalUsageMeter` before the rollback, and priced as production spend is.
- **The clock** is frozen at the case's `at`. Code that reads time from the database (`NOW()` in
  SQL) would not follow it; none does today, so keep it that way.
- **The judge** (`App\Evals\Judge\RubricJudge`) runs on a stronger model than the agents
  (`EVAL_JUDGE_PROVIDER`, `EVAL_JUDGE_MODEL`; by default its provider's smartest), never sees the agent's
  instructions, and runs only when every deterministic check passed. Its cost is reported apart
  and counts towards the spend limit.

## Editing agent instructions

Since spec 041 the Concierge's and the Advisor's instructions are built from small section classes:

- **Where**: `app/Ai/Prompts/Concierge/Sections/` and `app/Ai/Prompts/Advisor/Sections/`. The order
  is set in one list per agent: `ConciergePrompt::sections()` and `AdvisorPrompt::sections()`.
- **Kinds**:
  - An `AlwaysOnSection` has fixed words and is on every turn. Safety rules are always-on and
    carry `#[Safety]`.
  - A conditional section has an `appliesTo()` rule that reads only the turn state
    (`ConciergeTurnState`, `AdvisorTurnState`), never the clock or the database.
  - Names, dates and the hotel's persona go in the context sections at the end.
- **Order matters for behaviour**: moving the Concierge's rules around made it file a request for a
  guest with no reservation (spec 041), so its rules stay in their original order.
- **Tests**: each section's rule is a row in `ConciergePromptSectionsTest` or
  `AdvisorPromptSectionsTest`. `PromptSectionInventoryTest` fails by name when a section is missing
  from its list or its test, or when a safety section is conditional.
- **Advisor tools** are offered in groups (`App\Ai\Tools\Admin\ToolGroup`). A new tool needs its
  groups in `AdminToolset`.
- **After any change**, run `eval:run` and `eval:compare` as described above.

## Adding an agent

The Insights, Recommendation, Guest Memory, Turn Signal and Document Vision agents are not covered
yet. To add one:

1. Write a driver implementing `App\Evals\Drivers\AgentDriver` that calls the agent through its
   production entry point, and returns its structured output as `result` if it has one.
2. Register it: `EvalAgents::register('<agent>', <Driver>::class, [<tool names>])`, or add it to
   `EvalAgents` beside the Concierge and the Advisor.
3. Put its cases in `evals/cases/<agent>/`. Check a structured result with `result_field`.

`tests/Feature/AiPlatform/EvalStructuredAgentTest.php` shows a Turn Signal driver.
