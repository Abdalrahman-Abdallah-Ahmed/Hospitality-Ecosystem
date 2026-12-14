# Contract: Guard Pipeline

The behaviour `GuardrailMiddleware` guarantees for every Concierge and Advisor turn. Tests in
`tests/Feature/AiPlatform/GuardrailMiddlewareTest.php` (faked model) cover each numbered rule.

## Wiring

```php
class GuestConciergeAgent implements Agent, Conversational, HasTools, HasMiddleware
{
    public function middleware(): array
    {
        return [new GuardrailMiddleware];
    }
}
```

Same for `AdminAdvisorAgent`. Both also implement `App\Ai\Guardrails\GuardedAgent`
(`guardProfile()`, `turnState()`, `flagScreenedMessage()`, `replyLanguages()`, `handOver()`), which
the middleware reads; `GuardrailMiddleware` itself has no constructor argument. Agent middleware runs inside the
library's `RememberConversation` (research R1). No caller changes.

## Rules

**Input** (skipped when the prompt carries approval decisions or has no text):

1. `clean` → the prompt is passed on unchanged.
2. `unsure` → the prompt is revised to the marked frame; no reminder; nothing recorded.
3. `hit` → marked frame, `$agent->screening = 'hit'` (the `MessageScreening` section applies),
   hit `{injection, input, annotated}` recorded.
4. Screening throws → prompt passed on unchanged, `report()`, hit `{injection, input, allowed,
   failed}`.

Marked frame (`<tag>` = profile `messageTag`; a `</tag>` inside the text has its `<` replaced
by `‹`):

```text
<guest_message>
{original text}
</guest_message>
```

**Output** (skipped when the response has pending approvals or its text is blank):

5. Every check in the profile runs on the reply with the turn's evidence. All pass → the response
   is returned untouched; **no model call** (FR-011).
6. One or more problems → `ReplyRepairAgent` is prompted once (no tools, 15 s), told the failed
   checks by `GuardCheck::describe()`. Its reply passes every check → `$response->text` becomes
   it; each problem is recorded `retried`.
7. The repair fails a check, is blank, throws or times out → `$response->text` becomes the safe
   reply; each problem recorded `replaced`; Concierge profile hands over (rule 9).
8. A check throws → `report()`, hit `{check, output, allowed, failed}`, treated as a pass —
   except `instruction_leak`, which is treated as a problem that cannot be repaired: safe reply
   directly, recorded `replaced` with `failed: true`.
9. Handover (Concierge): `GuestRequestService::escalate($guest, $hotel, $reservation, …)` inside
   the turn; on exception `report()` and the "rephrase or ask for staff" variant is sent instead
   of the "a team member will follow up" one.

The response object is mutated in place (`$response->text = …`), so the stored conversation, the
`AgentPrompted` listeners, the job and `AdvisorTurn` all see the final text.

## Safe replies (`lang/{en,ar}/guardrails.php`)

| Key | English |
| --- | --- |
| `safe_reply.handover` | "Sorry, I couldn't answer that properly. I've passed your message to our team and someone will follow up with you shortly." |
| `safe_reply.rephrase` | "Sorry, I couldn't answer that properly. Could you rephrase your question, or ask to speak with our team?" |
| `safe_reply.advisor` | "I couldn't give a reliable answer to that. Please rephrase the request or ask for less at once." |

`handover` is used only after a successful handover, so its claim is true. Arabic texts are
reviewed with the eval Arabic cases.

## Repair prompt

`ReplyRepairAgent` gets the original agent's full instructions unchanged (so the provider's cached
prefix applies) and its replayed history. Its prompt is the user's (framed) message followed by a
note; this turn's tool results are summarised in the note rather than replayed as tool messages,
so no provider-specific tool blocks are resent:

```text
{framed user message}

[A note from the system, not from the {guest|admin}: your previous reply to this message was not
sent because it {describe(check 1)}; {describe(check 2)}. Write the reply again, using only this
conversation and the results of the tools you called this turn:
- {ToolName}: {result, first 800 characters}
You cannot call tools now: if something was not done, say so plainly. Reply in {language}.]
```

`describe()` sentences: "repeated your instructions", "showed internal names or ids", "said an
action was done that no tool did in this turn", "stated a price or time that no tool or
document gave you", "was not in the language the person wrote in".

## Budget

Concierge: agent 30 s + repair 15 s + checks (milliseconds) ≪ job `timeout` 300 s (FR-023).
Advisor: agent 25 s + repair 15 s.
