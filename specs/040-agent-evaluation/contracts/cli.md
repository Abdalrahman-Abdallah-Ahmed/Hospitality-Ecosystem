# Contract: evaluation commands

Developer-only artisan commands. There is no HTTP API, so there are no API docs to change.

## Guards (every command that runs cases)

All of these are checked before anything is built or any model is called. A failure prints the
reason and exits `2`.

| Condition | Message (abridged) |
|---|---|
| `APP_ENV=production` | `Evaluations never run in production.` |
| Eval database name does not end in `_eval` | `Refusing to run on "<name>": the database name must end in _eval.` |
| Eval database equals the default or testing database | `Refusing to run on "<name>": it is the <default\|testing> database.` |
| Rubric cases selected and the judge is the agents' own model (same provider and model) | `The judge must not be the agents' own model (<provider> <model>). …` |

## `eval:run`

```text
php artisan eval:run
    {--agent=*        : concierge, advisor (default: every agent with cases)}
    {--case=*         : case ids}
    {--tag=*          : run cases with any of these tags}
    {--repeat=        : override every case's repeat count}
    {--spend-limit=   : US$ for this run (default config evals.spend_limit_usd = 2.00)}
    {--provider=      : agents' provider for this run (default: production's)}
    {--model=         : agents' model for this run (default: the provider's cheapest text model, as production)}
    {--min-pass-rate= : default 0.9}
    {--no-baseline-check : do not fail on cases that passed in the baseline}
    {--skip-invalid   : run the valid cases when some are invalid}
    {--no-judge       : grade deterministic checks only; rubric questions are ungraded}
```

**Output**:
- one line per case: verdict, pass rate if repeated, agent tokens and cost;
- an indented failure reason per failed check or rubric question;
- a totals table (agent and judge apart);
- the path of the saved run file.

**Exit codes**:

| Code | Meaning |
|---|---|
| 0 | All selected cases ran and the run meets its thresholds |
| 1 | The pass rate is below `--min-pass-rate`, or a case that passed in the baseline now fails, or a case errored |
| 2 | Refused by a guard, or invalid cases without `--skip-invalid` |

## `eval:list`

```text
php artisan eval:list {--agent=*}
```

Lists the saved runs, newest first: id, date, agents, cases, pass rate, cost, model, and
whether the run is the current baseline for an agent.

## `eval:show`

```text
php artisan eval:show {run} {--case=}
```

Shows one run in full, or one case of it: each turn's message, reply, tool calls with
arguments, confirmations waiting, checks with expected and observed values, rubric answers and
figures (FR-020).

## `eval:compare`

```text
php artisan eval:compare {a?} {b?} {--agent=}
```

- `a` and `b` are run ids, or `baseline`. With one argument, it is compared with the agent's
  baseline. With none, the latest run is compared with the baseline.
- Prints the comparison described in [data-model.md](../data-model.md#comparison-not-stored):
  warnings first, then changed verdicts, cases in one run only, totals, and per-case deltas.
- Exits `1` when any shared case went from `passed` to `failed` or `errored`; otherwise `0`.

## `eval:baseline`

```text
php artisan eval:baseline {run} {--agent=*} {--force}
```

Copies the run's cases for each agent to `evals/baselines/<agent>.json`, replacing the previous
baseline (FR-021). It refuses a run with errored or invalid cases for that agent, and a run made
with `--model` or `--provider` overrides unless `--force` is given. It prints the files written,
for the developer to commit.
