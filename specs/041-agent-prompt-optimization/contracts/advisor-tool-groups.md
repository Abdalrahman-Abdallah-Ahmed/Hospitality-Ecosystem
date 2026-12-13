# Contract: Advisor Tool Groups and Router

## Group membership

Declared on each `AdminToolset` entry as `'groups' => [ToolGroup::X, …]`. Table in
[research.md R5](../research.md#r5--advisor-tool-groups). Every entry has at least one group
(inventory test).

`AdminToolset::for(User $user, ?string $conversationId, string $locale, ?ToolChoice $choice = null)`:
with `null` or `$choice->all`, today's full list; otherwise the entries whose groups intersect
`$choice->groups`, in today's order, each wrapped by `GuardedTool` exactly as today.

## Classifier — `AdvisorToolRouterAgent`

- Attributes: `#[UseCheapestModel]`, `#[MaxSteps(1)]`, `#[Timeout(8)]`; `HasStructuredOutput`.
- Input (prompt): `Earlier messages:` the last 6 user/assistant messages of the conversation
  (text only), then `Admin message:` the new message. Nothing from the hotel's records.
- Instructions: the group list (name + one line + two examples each, English and Arabic);
  "pick every group the request could need; `core` is always given, do not name it; answer
  `low` when the request is vague, spans more than three groups, or you are unsure".
- Output schema:

```json
{ "groups": ["rooms_housekeeping"], "confidence": "high" }
```

`groups`: array of `ToolGroup` values except `core`, may be empty (greeting, "what can you
do?"). `confidence`: `high` | `low`.

## Router — `AdvisorToolRouter::choose()`

Inputs: user, conversation id, message, whether the turn answers a pause, the pause's tool
names, attachments.

| Situation | Classifier | Result (`reason`) |
| --- | --- | --- |
| Turn answers a confirmation (`confirm`/`decline`) | not called | `core` + groups of the paused tools, which are the previous turn's (`confirmation`) |
| New message, valid `high` answer | called | answer + `core` + sticky, + `reservations_stays` if an image is attached (`classified`) |
| New message with only an image | not called | `core` + `reservations_stays` + sticky (`image`) |
| Exception / provider error | called | all (`fallback_error`) |
| Timeout | called | all (`fallback_timeout`) |
| Valid `high` answer naming no group | called | all (`no_group`): with only the core tools the model read its rules out word for word |
| Unknown group, wrong types, missing field | called | all (`fallback_invalid`) |
| `low` | called | all (`fallback_low_confidence`) |

**Sticky**: groups of every tool called on the previous assistant turn of the conversation
(from its stored tool calls, mapped by name to the entries' groups).

**Refusals before the turn**: the router runs inside the caller's `AiCostContext::for()`; a
spend-ceiling, subscription or credits refusal stops the turn first, so the classifier is
never called (FR-014). An `AiRefusedException` from the classifier itself is rethrown, not
turned into a fall-back.

**Events**: dispatches `AdvisorToolsChosen(ToolChoice $choice)` once per turn.

## Guarantees (tested in `AdvisorToolRouterTest` with a faked classifier)

- The offered names are a subset of `AdminToolset::for($user)` names, for admin and employee
  users (FR-012).
- Each fall-back row above offers exactly today's list.
- A pause's tools are offered on the confirming turn, and the confirmation runs.
- An employee without a permission is refused by the tool exactly as today when the group is chosen.
- The classifier's usage row has capability `admin_advisor` and the run's `ai_run_id`.
- No new meter event: credits debited for an Advisor turn are the same with and without the router.
