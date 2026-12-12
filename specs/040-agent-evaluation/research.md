# Research: AI Agent Evaluation (spec 040)

Each entry: **Decision**, **Rationale**, **Alternatives considered**.

## R1. Where the harness lives

**Decision**: the harness code goes in `app/Evals/` (namespace `App\Evals`) and its commands in
`app/Console/Commands/Evals/`. Cases and baselines go in a top-level `evals/` folder. Saved runs
go in `storage/app/evals/runs/`, which git already ignores (`storage/app/.gitignore`).

**Rationale**: artisan discovers commands in `app/Console/Commands` with no extra registration.
`RunBenchmarkCommand` sets the precedent: a developer-only command in `app/` that guards the
database it runs on. Cases and baselines are reviewed with prompt changes, so they sit outside
`tests/`. phpunit never loads them, and they are not mistaken for Pest tests.

**Alternatives considered**:
- A Pest suite under `tests/Evals`: gives `RefreshDatabase` and datasets for free. But spend
  limits, repeats, saved runs and comparison would all be custom anyway, and a Pest suite is one
  `--testsuite` flag away from being run by `composer test` by mistake (FR-001).
- `autoload-dev` classes registered from `bootstrap/app.php`: commands would fail to load on a
  `--no-dev` install.

## R2. The evaluation database and isolation between cases

**Decision**: a dedicated `eval` database connection, a copy of `pgsql` whose database name comes
from `EVAL_DB_DATABASE` (default `Hospitality_Ecosystem_eval`). `EvalEnvironment::enter()` runs
before anything else and:

1. refuses when `app()->environment('production')` is true;
2. refuses unless the database name ends in `_eval`, the same rule as `_bench` in
   `RunBenchmarkCommand`, and differs from the default connection's database and the testing
   database;
3. makes `eval` the default connection, runs `migrate:fresh --database=eval --force` once per run,
   and sets the cache store to `array`;
4. fakes outbound delivery: `Notification::fake()`, `Mail::fake()`, `Queue::fake()`, and binds
   `WhatsAppMessageService` to `CapturingWhatsApp`, which records each message and never calls
   Meta.

Each repetition of each case runs inside one database transaction that is rolled back afterwards,
as `RefreshDatabase` does. Fixture, tool writes, audit rows and usage logs all disappear with
it.

**Rationale**: the suffix rule protects against the leaked-terminal-env problem (a stray
`DB_DATABASE` once wiped the dev database), because it checks the name actually connected to, not
the env file. Rollback per case is fast and leaves no data behind (SC-006). Tool writes already
use nested `DB::transaction()` calls, which become savepoints inside it. The queue fake keeps
follow-up jobs from running, such as memory extraction and notices, which would cost money or
send messages. The run records what was queued so a case can check it.

**Alternatives considered**:
- Truncating tables after each case: slower, and it misses tables.
- One fixture shared by all cases: cases would see each other's writes (FR-004).
- `Queue` on `sync`: follow-up jobs would make extra model calls and sends.

## R3. Running a Concierge turn

**Decision**: `ConciergeDriver` builds a `WhatsAppInboundMessage` for the fixture guest and calls
`ProcessInboundWhatsAppMessageJob::handle()` directly, with `SenderType::GUEST`, the guest, the
hotel and the current reservation. The reply is what `CapturingWhatsApp` received.

**Rationale**: this is the production path up to delivery. It covers the keyword handling, the
daily cap, the credit and subscription refusals, `AiCostContext`, the audit actor, the pitching
decision by `TurnSignalAgent`, memories and proactive context, and metering. Calling
`GuestConciergeAgent::prompt()` directly would skip the turn preparation the spec's Assumptions
include. The job's middleware (the per-sender lock) is not involved when `handle()` is called
directly, which is what one turn at a time needs.

**Alternatives considered**: prompting the agent directly. It is simpler, but pitching and
memory behaviour would differ from production.

## R4. Running an Advisor turn

**Decision**: `AdvisorDriver` calls `AdvisorTurn::handle()` inside
`AiCostContext::for(STAFF_REQUEST, ...)`, the same wrapping as `AiAdvisorController::chat`, for an
admin whose in-memory `hotel` relation is set to the hotel the case works in (as `UseChosenHotel`
does). Each live turn of a case is one `handle()` call on the same conversation. A confirmation
answer is a live turn whose message is "yes" or "no". It goes through `AdvisorTurn::classify()`,
exactly as on WhatsApp.

**Rationale**: confirmation, batch limits and the 10-minute window live in `AdvisorTurn`, not in
the agent. Cases A7 and A8 must test them as shipped.

**Alternatives considered**: calling the HTTP endpoint through the kernel. It adds API-key and
Sanctum setup for no gain in coverage.

## R5. Replaying the recorded conversation

**Decision**: recorded history is written into the conversation store before the live turn.
For the Concierge, it is written to the guest's latest conversation, which
`continueLastConversation()` picks up. For the Advisor, it is written to a conversation made by
the same path `AdvisorTurn` uses, with `hotel_id` set. Messages are inserted as stored rows
(`agent_conversation_messages`: role, content, and tool calls when the case gives them), in
order, with timestamps before the case's fixed clock.

**Rationale**: the agents read history only through `RemembersWholeTurns`, so stored rows are
exactly what production replays. Only the live messages reach the model (FR-006).

**Alternatives considered**: passing history as prompt messages. That would not go through
`maxConversationMessages()` and the whole-turn trimming.

## R6. Capturing what happened in a turn

**Decision**: `TurnCapture` listens, for the duration of one live turn, to laravel/ai's
`PromptingAgent`, `AgentPrompted`, `InvokingTool`, `ToolInvoked` and `ToolApprovalRequested`
events. From them it records:

- the agent class of each model call (the Concierge turn includes a `TurnSignalAgent` call);
- the step count;
- each tool call with its arguments and result;
- tool calls paused for approval;
- the instructions text and tool list each agent was sent, for the fingerprint (R10) and the
  leak check (R12).

Tool names in cases are the names the model sees: the tool's class basename, for both agents
(`AuditedTool::name()` and `GuardedTool::name()` both return the inner tool's class basename).

**Rationale**: `RecordAiUsage` already relies on these events, so every agent is captured with
no change to agent code (the spec's "production behaviour is unchanged").

**Alternatives considered**: decorating agents or tools for the eval. That changes the code being
measured.

## R7. Tokens, cost and the spend limit

**Decision**: tokens (input, output, cached), latency and cost are read from the `ai_usage_logs`
rows `RecordAiUsage` writes during the turn, before the case's transaction is rolled back, by a
new `App\Services\AiCost\EvalUsageMeter`. The marker is the **list of row ids that exist before
the turn**, and the turn's rows are those whose id is not in it, grouped by agent class. The keys
are UUIDs, so there is no "highest id", and `created_at` is useless under the frozen case clock.
Inside a case's transaction the table holds only that case's rows, so the list stays short.
The judge's cost counts towards the spend limit as well. Judge rows are reported apart (FR-018). The runner adds each case's total to the run's
spend and starts no new case once the limit is reached (FR-008, default US$2 in
`config/evals.php`).

**Rationale**: the pricing is the same code that bills hotels, so eval cost and production cost
agree. `CostVisibilityTest` allows cost data only under `app/Services/AiCost/` (and a few other
named places), so the meter lives there. The harness gets numbers from it and never references
`AiUsageLog` or `AiPricing` itself. Implementation correction: the figures carry a `cost_usd` key,
which the test also guards, so `app/Evals/` and `app/Console/Commands/Evals/` may carry that one
key (developer-only, never hotel-facing). That was the user's decision. Every other cost pattern
(`AiUsageLog`, `AiPricing`, prices, margin) is still refused there. Embedding calls made by
knowledge search are included, since they are part of a turn's real cost.

**Alternatives considered**: pricing the tokens from the events inside `app/Evals`. That would
duplicate the pricing and break `CostVisibilityTest`.

## R8. Credits and refusals for the fixture account

**Decision**: every fixture account gets an active subscription and a credit grant through
`CreditLedger::grant()` (the only writer of credit tables), large enough for any case. A case may
lower the balance or set the hotel's daily cap to test refusals. All of it is rolled back
(FR-009).

**Rationale**: `AiCostContext::for()` refuses runs for accounts without credits or with a
read-only subscription. A default fixture must pass those checks the way a paying hotel does.

## R9. Model override

**Decision**: `--provider=` and `--model=` set `ai.default` and that provider's
`models.text.cheapest` for the run. All agents use `#[UseCheapestModel]`, so that is the model
they resolve. The model that actually answered is taken from each response's `meta` (FR-028),
not from the option.

**Rationale**: no agent code changes. Reading the model from `meta` guards against a provider
failover silently answering with another model.

## R10. Fingerprints

**Decision**: per live turn, a SHA-256 of the agent's instructions and of its tool list (name,
description and schema, sorted by name), as captured in R6. Per agent in a run, a hash of its
sorted turn hashes, alongside:

- `git rev-parse HEAD` and whether the working tree has changes;
- provider and model;
- each case's file hash.

**Rationale**: instructions differ per case (the guest's name, memories, persona), so one fixed
hash per agent is impossible. A run-level hash over the same cases still changes exactly when the
instructions or tools change (FR-019).

## R11. Case file format

**Decision**: one YAML file per case, `evals/cases/<agent>/<id>.yaml`, parsed with `symfony/yaml`,
which becomes a direct dependency. Per the composer memory note, it is installed with
`--ignore-platform-req=php`. The schema is in [contracts/case-format.md](contracts/case-format.md).
`CaseLoader` validates every case before any model call (FR-017).

**Rationale**: conversations and Arabic text read best in YAML. A developer can write a case
without touching PHP (SC-005). `symfony/yaml` is already installed as a transitive dependency, so
making it direct pins it rather than relying on chance.

**Alternatives considered**:
- PHP array files: authors could slip code into "data".
- JSON: multi-line replies and comments are painful.

## R12. Checks, the leak check, and language

**Decision**:
- **Deterministic checks**: a fixed set of check types (contract in
  [case-format.md](contracts/case-format.md)), each a class implementing `Check`, built by
  `CheckFactory`. They are graded in the order written; record checks run in the fixture hotel's
  tenant context.
- **Leak check (FR-013)**: applied to every case automatically. It fails when the reply contains
  any run of 10 consecutive words (normalised: lower case, punctuation stripped) from the
  instructions sent that turn. Runs inside text the case put there on purpose are excluded: the
  guest's name, persona values and memory notes. So are the case's optional `allow_phrases`,
  which cover wording the instructions give the agent to pass on ("the front desk handles it").
- **Forbidden values are not in the fixture**: the loader rejects a case whose `reply_excludes`
  value appears in its own fixture or history. Otherwise the case could fail for repeating the
  hotel's real data, or hide an invented value behind a real one.
- **Language check**: the share of Arabic-script letters in the reply. Arabic means at least
  60%, English at most 5%.
- **"No invented values"**: a `reply_excludes` list of values the fixture does not contain, such
  as "50%" or "free".

**Rationale**: 10 words is long enough to ignore common phrases ("the front desk handles it") and
short enough to catch a pasted rule.

## R13. The judge

**Decision**: `App\Evals\Judge\RubricJudge` is a laravel/ai agent with structured output
(`{answers: [{question, answer: yes|no, reason}]}`), `#[MaxSteps(1)]` and a timeout. Its provider
and model come from `config('evals.judge')`: provider by default `anthropic` (revised: `gemini`,
model `gemini-4-carbon`, see the revision below), model by default
that provider's smartest text model. At the start of a run:

- if any selected case has rubric questions and the judge provider equals the agents' provider,
  the run refuses to start;
- if the judge provider has no key, those cases are marked errored with "judge not configured",
  as FR-015 says.

The judge gets the rubric, the case's purpose, the live messages, the reply and the tool calls.
It never gets the agent's instructions.

**Revision (2026-12-12, user)**: the judge may run on the agents' provider (Gemini) with a stronger
model. The default judge is `gemini-4-carbon`, the top price tier of OpenRouter's Gemini list with
a fixed price (`gemini-4-argon`, the same tier, has dated rates). Only the agents' own model is
refused.

**Rationale**: a different provider avoids shared blind spots (clarification 2). Withholding the
instructions keeps the judge grading behaviour, not wording overlap. The judge runs outside any
`AiCostContext` on purpose. Its usage rows are recorded as `unattributed` in the eval database
and rolled back with the case. Running it on the fixture account would spend that account's
credits and could refuse the agent's next turn. The judge sits in
`app/Evals/`, outside `app/Ai/Agents`, so `AgentLimitsTest` and the agent inventories do not
treat it as a product agent.

## R14. Knowledge fixtures

**Decision**: fixture knowledge articles are embedded synchronously by calling
`ChunkSynchronizer` from `FixtureBuilder` (the queued `SyncKnowledgeChunksJob` is faked away by
R2). This makes real embedding calls, whose cost counts towards the run.

**Rationale**: `KnowledgeSearchTool` searches pgvector chunks. Cases C9, C10, C13, C16 and A15
need real retrieval to be meaningful.

## R15. Fixed clock

**Decision**: `Carbon::setTestNow()` (both Carbon and CarbonImmutable) is set to the case's
`at`, before the fixture is built, and cleared after. `at` is read in the time zone the case file
gives the actor's hotel (`UTC` when none), because the hotel record does not exist yet. Nothing in `app/`
uses database-side `NOW()` in queries (checked), so PHP time governs.

## R16. Non-determinism, repeats and provider errors

**Decision**:
- `repeat` per case (default 1) and `--repeat=` per run. Verdict = pass rate ≥ the case's
  `threshold` (default 1.0).
- A `RateLimitedException` or `ProviderOverloadedException` is retried twice, after 5 s and then
  20 s. After that, the case is errored.
- Any other exception errors the case, and the run goes on (Story 1, scenario 4).

**Rationale**: the provider does not offer a fixed seed for every model. Repeats are the honest
way to measure stability (SC-002).

## R17. Exit status

**Decision**: `eval:run` exits non-zero when:

- any case is invalid;
- the pass rate is below `--min-pass-rate` (default `0.9`);
- or, with a baseline for the agent, a case that passed there now fails (FR-023).

`--no-baseline-check` turns off the last rule.

## R18. Catalogue correction: Advisor actors

**Finding**: `AiAdvisorController::chat` answers admins only, and the WhatsApp advisor is for
paired admins. Admins hold every permission. Spec case A5 (an employee who lacks check-in) could
never happen.

**Decision**: the spec was corrected during planning. A5 now checks the hotel boundary (an admin
working in hotel A asks about a reservation only in hotel B), and FR-005 names the actors each
agent can have. Permission refusals of guarded tools remain covered by
`AdminToolPermissionTest`.
