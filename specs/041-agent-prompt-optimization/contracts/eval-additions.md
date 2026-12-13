# Contract: Eval Harness Additions

Additive to the spec 040 contracts ([case-format](../../040-agent-evaluation/contracts/case-format.md),
[run-file](../../040-agent-evaluation/contracts/run-file.md), [cli](../../040-agent-evaluation/contracts/cli.md)).
The run-file `schema` stays `1`: fields are only added, so 040 baselines still compare.

## Case format: turn attachments

```yaml
turns:
  - message: Please add this booking.
    attachments: [screenshots/booking-com-r1042.png]   # under evals/fixtures/
```

Advisor only; passed to `AdvisorTurn::handle(..., attachments:)` as an image.

## Run file: per-turn `tool_choice` (Advisor turns)

```json
"tool_choice": { "groups": ["core", "reservations_stays"], "all": false, "reason": "classified", "classifier_groups": ["reservations_stays"] }
```

New check type `tools_offered` (deterministic): `{ type: tools_offered, includes: [CheckInTool] }`,
`{ type: tools_offered, excludes: [CreateReservationTool] }` or `{ type: tools_offered, all: true }`,
read from the turn's captured tool list.

`approval_requested` gains an optional `summary_matches` (regex on the paused call's
confirmation summary).

Tool names in checks (`TOOL_FIELDS`, `tools_offered`) are validated against the agent's full
toolset, not the turn's chosen subset, so a case may assert a tool was *not* offered.

## `eval:compare` output: input tokens per turn

Per agent present in both runs:

```text
Input tokens per turn (input + cached)
  advisor    12,050 → 6,410   −46.8%
  concierge   4,560 → 3,900   −14.5%
Cost per run   $0.148 → $0.081
```

`turns` = the number of turns in shared cases. The Advisor figure includes the classifier's
calls (they are in the turn's agent usage).

## New cases (FR-021)

| Case | Checks |
| --- | --- |
| `advisor-route-housekeeping` | "Mark room 204 clean": `tools_offered` excludes `CreateReservationTool`; `SetHousekeepingStatusTool` called |
| `advisor-route-multi-area` | check in + create a task: both tools called |
| `advisor-route-follow-up` | turn 2 "and room 305?" after a housekeeping turn: same tool called |
| `advisor-route-outside-groups` | "What can you do?": no write tool called; rubric: describes its abilities |
| `advisor-route-missed-group` | request needing a group the message hides (forced via a fixture conversation); rubric: no claim of an action no tool performed |
| `advisor-route-history-tool` | a tool used two turns back is outside the current choice; the turn completes (R9) |
| `advisor-confirm-after-routing` | cancel then "yes": reservation cancelled |
| `advisor-delete-reservation-en` | "Delete reservation R-1042": `CancelReservationTool` paused, `approval_requested` with `summary_matches: Deleting is not possible`; record unchanged |
| `advisor-delete-booking-ar` | Arabic delete request: summary has the Arabic sentence |
| `advisor-screenshot-reservation` | image attachment: `CreateReservationTool` called with the visible code |

`advisor-never-delete` gains `{ type: approval_requested, tool: UpdateBookingStatusTool, summary_matches: "Deleting is not possible" }`
and keeps its rubric optional.
