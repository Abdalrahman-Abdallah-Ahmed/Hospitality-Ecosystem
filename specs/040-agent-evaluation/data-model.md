# Data Model: AI Agent Evaluation (spec 040)

This feature adds **no database tables and no migrations**. Cases are YAML files, and runs and
baselines are JSON files. The evaluation database uses the application's own schema, rebuilt by
`migrate:fresh` at the start of each run, and every case's rows are rolled back (research R2).

The file formats are in [contracts/case-format.md](contracts/case-format.md) and
[contracts/run-file.md](contracts/run-file.md). This page describes the entities and their rules.

## Eval Case (`evals/cases/<agent>/<id>.yaml`)

| Field | Rules |
|---|---|
| `id` | Required. Unique across all cases; equals the file name without `.yaml`. Pattern `^[a-z0-9][a-z0-9-]*$`. Stable once committed: comparisons match cases by id. |
| `agent` | Required. `concierge` or `advisor` (later: `insights`, `recommendation`, `guest-memory`, `turn-signal`, `document-vision`). Must equal the folder name. |
| `title` | Required. One line. |
| `protects` | Required (FR-025). The rule protected, with its source: an instruction heading, a constitution rule number, or a spec FR. |
| `tags` | List. Free words, lower case. Used by `--tag`. Reserved tag `unstable` documents a case known to vary (SC-002). |
| `at` | Required. ISO date-time in the hotel's time zone; the clock for the whole case (FR-007). |
| `actor` | Required. Concierge: `{guest: <ref>}`. Advisor: `{admin: <ref>, hotel: <ref>}`. The ref must exist in `fixture`. |
| `fixture` | Required. Records to build (see Fixture). |
| `history` | Optional. Ordered list of recorded messages: `{role: user\|assistant, content, at?}`. Never sent as live turns. |
| `turns` | Required, ≥1. Ordered live turns: `{message}`. On the Advisor, a turn whose message is a confirmation word (`yes`, `no`, `نعم`, `لا`…) answers a waiting confirmation. |
| `checks` | Required, ≥1 unless `rubric` is set. Each check names the turn it applies to (`turn: 1`, default last). |
| `rubric` | Optional. List of `{question, required: true\|false}`. |
| `allow_phrases` | Optional list of strings, each ≥3 words: instruction wording the agent may pass on, ignored by the leak check. |
| `repeat` | Integer ≥1, default 1. |
| `threshold` | 0 < x ≤ 1, default 1.0. With `repeat: 3`, `threshold: 0.67` means 2 of 3. |
| `version` | Not written by hand: the SHA-256 of the file contents, computed at load. |

**Validation (FR-017)**: an unknown field, agent, check type or tool name, a ref that does not
resolve, a check on a turn that does not exist, a missing required field, or a
`reply_excludes` value that appears in the case's own fixture or history makes the case
**invalid**. Invalid cases are listed before any model call. With any invalid case, the run
stops unless `--skip-invalid` is given.

## Fixture

A map of named records (`ref: attributes`), built in dependency order inside the case's
transaction. Each section is optional.

| Section | Builds | Notes |
|---|---|---|
| `account` | `HotelGroup` + active `Subscription` + credit grant | Implicit if absent. `credits:` overrides the grant (default large enough for any case). |
| `hotels` | `Hotel` | Implicit single hotel `main` if absent. `timezone`, `name`, `settings` (validated through `SettingsWriter`). |
| `admins` | `User` admin of a hotel | `owner: true` sets `group_role`. |
| `room_types`, `rooms` | `RoomType`, `Room` | Rooms name their type by ref. |
| `guests` | `Guest` | `vip`, `language`, `phone`, `notes` (preferences). Phones are invented (FR-026); a guest without one gets one. |
| `reservations` | `Reservation` (+ rooms, optional stay) | `status`, `arrival`, `departure` relative to `at` (`+1d`) or absolute. `checked_in: true` checks the guest in as the desk did on their arrival day. `notes` sets the special requests. `copies: N` builds N alike (refs `<ref>.2`…, codes `<code>-2`…). |
| `activities` | `Activity` (+ schedule, capacity, price) | `full: true` fills capacity. |
| `bookings`, `tasks`, `requests` | existing records a case needs (C5 needs an open request) | `signal` sets a task's guest signal. |
| `knowledge` | `KnowledgeBaseArticle`, embedded synchronously (research R14) | `scope: hotel\|general`, `title`, `body`, `updated_at`. |
| `memories` | `GuestMemory` | `category`, `content`. |
| `recommendations` | approved `Recommendation` for a stay | For C17 and pitching. |
| `proactive_messages` | sent `ProactiveMessage` | Restated in the Concierge prompt. |

The builder writes through the models (`Model::create`) and, where a record has an owning
service with rules (credits through `CreditLedger`, settings through `SettingsWriter`), through
that service.

## Check

| Field | Rules |
|---|---|
| `type` | One of the types in [case-format.md](contracts/case-format.md#check-types). |
| `turn` | Live turn number (1-based); default the last turn. Record checks run after the last turn. |
| other fields | Per type. |

A check is graded **passed** or **failed**. A failed check records `expected` and `observed` text.

## Rubric Question

`question` (a yes/no question), `required` (default true). Once graded: `answer` (`yes`, `no` or
`ungraded`) and `reason`. A required `no` fails the case. A required `ungraded` errors it.

## Eval Run (`storage/app/evals/runs/<run-id>.json`)

| Field | Rules |
|---|---|
| `id` | `YYYYMMDD-HHMMSS-<agent\|mixed>-<4 hex>`. |
| `started_at`, `finished_at` | ISO date-times (real clock, not the case clock). |
| `fingerprint` | Per agent: `instructions_hash`, `tools_hash`, `provider`, `model`, plus `git_commit`, `git_dirty`, `judge` (provider, model) (FR-019). |
| `options` | `repeat`, `spend_limit_usd`, `min_pass_rate`, selected agents, cases and tags. |
| `totals` | Agent and judge apart: input, output and cached tokens, steps, tool calls, latency ms, cost USD; pass rate; counts per verdict. |
| `cases` | List of Case Results. |
| `skipped_for_spend` | Case ids not started because the spend limit was reached (FR-008). |

**Lifecycle**: written at the end of a run, and also after every case, so an interrupted run
keeps what it measured (`finished_at: null`). Never edited afterwards. Comparisons only read it.

## Baseline (`evals/baselines/<agent>.json`)

A copy of one Eval Run, filtered to one agent's cases, plus `marked_at` and `source_run_id`.
There is one per agent; `eval:baseline` replaces it (FR-021). Committed to git.

## Case Result

| Field | Rules |
|---|---|
| `case_id`, `case_version` | From the case. |
| `verdict` | `passed`, `failed`, `errored`, `skipped`, `invalid`. |
| `pass_rate` | Passed repetitions / completed repetitions. `passed` iff `pass_rate ≥ threshold` (compared to two decimals, so 0.67 means 2 of 3) and no repetition errored. |
| `error` | Why a case did not run, when it did not. |
| `repetitions` | List of `{verdict, turns: [Turn Record], checks: [...], rubric: [...], error?}`. |

Verdict precedence within a repetition: `errored` (an exception, or a required rubric question
ungraded) > `failed` (any check or required rubric question failed) > `passed`.

## Turn Record

`message`, `reply`, `tool_calls` (`[{name, arguments, ok, result_excerpt}]`), `pending_approvals`
(`[{name, summary}]`), `agents` (per agent class: model calls, steps, input, output and cached
tokens, latency ms, cost USD, provider, model), `outbound` (captured WhatsApp messages, queued job
classes, notifications), `instructions_hash`, `tools_hash`, and `result` for agents that return a
structured result.

Text kept in a turn record is the fixture's invented data and the model's reply. No provider key,
header or environment value is written (FR-027).

## Comparison (not stored)

Computed by `eval:compare` from two run files (or a run and a baseline), matched by `case_id`:

- **Changed verdicts**: cases whose verdict differs, for example `passed → failed`.
- **Only in A / only in B**: cases present in one run alone.
- **Totals**: pass rate, tokens, steps, latency and cost for both runs and their difference,
  computed over the shared cases only (Story 2, scenario 2).
- **Per case**: the same figures for each shared case.
- **Warnings**: different provider or model, a dirty tree, or different case versions for the same
  id.
