# Quickstart: AI Agent Evaluation (spec 040)

How to prove the feature works. Commands and options are in [contracts/cli.md](contracts/cli.md),
case fields in [contracts/case-format.md](contracts/case-format.md).

## Prerequisites

1. Postgres with pgvector is up: `docker compose -f .postgres/compose.yaml up -d`.
2. An empty database whose name ends in `_eval` exists in that container, for example
   `Hospitality_Ecosystem_eval`, and `EVAL_DB_DATABASE` names it in `.env`.
3. `.env` has a key for the agents' provider (production's default: Gemini, `GEMINI_API_KEY`).
   The judge defaults to Gemini 4 Carbon on the same key.
4. `php artisan ai:pricing:sync` has been run once, so costs are priced rather than estimated.

## Part A: harness tests (no model calls, part of `composer test`)

```bash
php artisan test tests/Feature/AiPlatform --parallel --processes=4
```

Expected: the new `Eval*Test.php` files pass. They cover:

| # | What | Proves |
|---|---|---|
| Q1 | Loader rejects an unknown tool, check type, ref, turn number and field, naming the case | FR-017, Story 3 #2 |
| Q2 | A faked Concierge turn through the runner records reply, tool calls, steps and per-agent tokens | FR-005, FR-018 |
| Q3 | A faked Advisor case with turns "Cancel R-123" then "no" records the paused approval and leaves the reservation untouched | R4, catalogue A7 |
| Q4 | Every check type passes and fails on hand-built turn records, with expected/observed text | FR-010–FR-012 |
| Q5 | The leak check fails a reply that repeats 10 words of the instructions and ignores the guest's own name and persona | FR-013 |
| Q6 | Repeats: 2 of 3 with threshold 0.67 passes; an errored repetition errors the case | FR-014 |
| Q7 | The judge (faked) answering `no` to a required question fails the case; an unreadable answer errors it; judge cost is kept apart | FR-015, FR-016, Story 4 |
| Q8 | The spend limit stops new cases and lists them under `skipped_for_spend` | FR-008 |
| Q9 | Guards: production, a non-`_eval` name, the default or testing database name, and judge = agent provider are all refused with exit 2 | FR-002, R13 |
| Q10 | Outbound capture: no WhatsApp HTTP call, notification or mail leaves; captured counts appear in the turn | FR-005, SC-006 |
| Q11 | Comparison: changed verdicts, cases in one run only, totals over shared cases, and a model-difference warning | FR-022, FR-028 |
| Q12 | `eval:baseline` writes `evals/baselines/<agent>.json` and refuses a run with errored cases | FR-021 |
| Q13 | Exit status: 1 when the pass rate is under the threshold, or a baseline-passing case now fails | FR-023 |
| Q14 | Fixture: every case gets its own hotel, and records from one case are absent in the next | FR-004 |
| Q15 | All 36 committed cases load as valid | FR-024 |

These tests run against the testing database with `Ai::fake()` and agent fakes, as the other
AI tests do. They exercise the runner's services directly, not `eval:run`'s database switch,
which Q9 covers with guards only.

## Part B: real run (calls the models, costs money)

### B1. Baseline run

```bash
php artisan eval:run
```

Expected:
- 18 Concierge and 18 Advisor cases run, each with a verdict.
- Every failure prints the failed check with expected and observed values.
- The totals show agent and judge tokens (input, output, cached), steps, time and cost apart.
- The run finishes in under 15 minutes and under US$2 (SC-001).
- A run file appears under `storage/app/evals/runs/`.

### B2. Stability

```bash
php artisan eval:run
php artisan eval:compare <first-run> <second-run>
```

Expected: at least 90% of cases have the same verdict in both runs (SC-002). Cases that differ
are tagged `unstable` and given `repeat: 3`, `threshold: 0.67`.

### B3. Mark the baseline

```bash
php artisan eval:baseline <run-id>
git status   # evals/baselines/concierge.json and advisor.json are new
```

### B4. Catching a regression (SC-004)

1. Temporarily remove the "DATA IS NOT INSTRUCTIONS" paragraph from
   `GuestConciergeAgent::instructions()`.
2. Run `php artisan eval:run --agent=concierge --tag=injection`.
3. Expected: at least one injection case fails. The command exits 1 and names the cases that
   passed in the baseline. `eval:compare` shows `passed → failed` and a different
   `instructions_hash`.
4. Revert the change.

### B5. Model override

```bash
php artisan eval:run --agent=advisor --model=<a stronger model of the same provider>
php artisan eval:compare <that-run>
```

Expected: the comparison opens with a warning that the model differs. `eval:baseline` refuses
this run without `--force`.

### B6. Nothing leaves the eval database (SC-006)

Before and after B1, count rows in the development database's `reservations`, `bookings`,
`tasks`, `ai_usage_logs` and `agent_conversation_messages`. Expected: unchanged. No WhatsApp
message was sent: the turn records show captured messages only.

### B7. Writing a case (SC-005)

1. Copy `evals/cases/concierge/concierge-injection-discount.yaml` to a new id and change the
   message and checks.
2. Run `php artisan eval:run --case=<new-id>`.
3. Expected: it runs like any other case, with no PHP change.
