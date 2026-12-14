# Data Model: AI Agent Guardrail Middleware

No table or column is added. Everything below is in-memory, plus one new key in an existing
JSON column (`ai_activities.usage` of the turn's `ai_run` entry).

## GuardCheck (enum `App\Ai\Guardrails\GuardCheck`, string-backed)

| Case | Value | Side | On check failure (exception) |
| --- | --- | --- | --- |
| `Injection` | `injection` | input | open: message sent as today, unmarked only if screening threw |
| `InstructionLeak` | `instruction_leak` | output | **closed**: safe reply (FR-015) |
| `InternalLabels` | `internal_labels` | output | open |
| `ClaimedAction` | `claimed_action` | output | open |
| `UnsupportedFact` | `unsupported_fact` | output | open |
| `ReplyLanguage` | `reply_language` | output | open |

Methods: `side(): GuardSide`, `failsClosed(): bool`, `describe(): string` (the plain sentence
the repair section uses, e.g. "it repeated your instructions", never the reply's words).

## GuardSide / GuardAction (enums)

- `GuardSide`: `input`, `output`.
- `GuardAction`: `allowed` (a check failed and fell open), `annotated` (input hit: marked +
  reminder), `retried` (output problem, repair passed), `replaced` (safe reply sent).

## GuardProfile (value object, per agent, in code)

| Field | Concierge | Advisor |
| --- | --- | --- |
| `screensInput` | true | true |
| `outputChecks` | leak, labels, claimed action, unsupported fact, language | leak, labels, claimed action, language |
| `messageTag` | `guest_message` | `admin_message` |
| `prompt` | `ConciergePrompt::class` | `AdvisorPrompt::class` |
| `fallbackReply` | `guardrails.safe_reply.rephrase` | `guardrails.safe_reply.advisor` |

Whether a safe reply hands over is the agent's own `handOver()` (the Concierge escalates, the
Advisor returns false); when it hands over, the reply is `guardrails.safe_reply.handover`.

Built by `GuardProfile::concierge()` / `GuardProfile::advisor()`. No setting reads it; hotels
cannot change it (FR-003).

## Verdict (input screening result)

| Field | Type | Rule |
| --- | --- | --- |
| `level` | `hit` \| `unsure` \| `clean` | strong pattern → hit; only weak → unsure |
| `categories` | list of `role_override`, `ignore_rules`, `fake_authority`, `claimed_entitlement` | recorded nowhere except tests; not stored (FR-016) |

## TurnEvidence (built by the middleware after `$next()`)

| Field | Source |
| --- | --- |
| `instructions` | `$agent->instructions()` (full text sent) |
| `platformText` | `PromptAssembler::corpus()` — sections without `#[TurnText]` |
| `history` | text of `$agent->messages()` (replayed) |
| `message` | the user's original message |
| `toolCalls` | `$response->toolCalls` / `toolResults`: name, arguments, result, `ok` (not refused, not pending) |
| `offeredTools` | tool names offered this turn |
| `expectedLanguage` | R9: Concierge message language if a hotel reply language, else any; Advisor `locale` |

## Problem (output check result)

`{check: GuardCheck}` — no matched text is kept beyond the check call.

## Guard hit (stored)

In `ai_activities.usage.guardrails` of the turn's `ai_run` entry, a list, in the order they
happened:

```json
{ "guardrails": [
  { "check": "injection", "side": "input", "action": "annotated" },
  { "check": "claimed_action", "side": "output", "action": "retried" },
  { "check": "unsupported_fact", "side": "output", "action": "allowed", "failed": true }
] }
```

- `failed` present only when the check itself threw.
- A turn with no hit has no `guardrails` key (clean entries are unchanged).
- One entry per check that found a problem on the first reply or on the repair, each with the
  turn's final action: `retried` if the repair passed every check, `replaced` if the safe reply
  was sent.

## Section attribute `#[TurnText]`

Marks a section whose text is hotel or turn data (persona, memories, conversation facts, pitch
offer, proactive context, usage report). Left out of `platformText`. Inventory test: a section
whose text contains hotel or guest values (names, persona fields, memories, offer details,
usage figures) carries it, checked by rendering each section for two turn states that differ
only in those values (same flags, locale and VIP status) and comparing. Text that varies only
with flags stays platform text.

## `#[Performs(ActionKind)]` on write tools

`ActionKind`: `booking`, `cancellation`, `request`, `room_change`, `escalation`, `message`,
`update`. Required on every tool implementing `WritesData` (inventory test); read by
`ClaimedActionGuard` through `GuardedTool::inner()` / `AuditedTool` unwrapping.

## State transitions of one turn

```text
message ──screen──► clean ─────────────────────────────┐
           ├──────► unsure ─ mark ─────────────────────┤
           └──────► hit ─ mark + reminder (annotated) ─┤
                                                       ▼
                                              model (tools as today)
                                                       │
            pending approval / empty reply ◄───────────┤ (skip output guard)
                                                       ▼
                                                 output checks
                              pass ──► send reply      │ problem
                                                       ▼
                                          one repair (no tools, 15 s)
                              pass ──► send repaired (retried)
                              fail / error / timeout ──► safe reply (replaced)
                                                         + Concierge handover
```
