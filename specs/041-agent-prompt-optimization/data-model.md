# Data Model: AI Agent Prompt Optimization

No database table or column is added. The entities below are in-memory objects, plus one new
key in an existing JSON column.

## Section (interface `App\Ai\Prompts\Section`)

| Field | Type | Rule |
| --- | --- | --- |
| `name()` | string, snake_case, unique per agent | used in tests and error messages |
| `appliesTo(state)` | bool | pure: reads only the turn state |
| `text(state)` | string | pure; no clock, no query |

- **AlwaysOnSection** (abstract): `appliesTo()` final, always true; `text()` reads no state.
- **`#[Safety]`**: allowed only on `AlwaysOnSection` subclasses (inventory test).
- **Kinds by position**: always-on → conditional → context. Context sections are conditional
  sections whose text carries per-turn values; they are listed last.

## ConciergeTurnState

| Field | Source |
| --- | --- |
| `hotelName`, `guestFirstName` | hotel, guest |
| `today` | hotel timezone, read once |
| `isVip` | `guest.is_vip` |
| `persona` | `HotelSettings::for($hotel)->section(AI_CONCIERGE)`, null when all defaults |
| `pitchOffer` | `pitchTurn?->mayPitch() ? offer : null` |
| `proactiveMessages` | sent to this guest in the last 24 h (today's query) |
| `memories` | `GuestMemoryService::forConcierge()` |
| `hasOfferedRecommendations` | reservation has a recommendation with `delivered_at` or `pitch_decision_id`, or `pitchOffer` set, or a proactive pitch in `proactiveMessages` |
| `offeredTools` | names of the tools `tools()` returns this turn |

Optional fields (`persona`, `proactiveMessages`, `memories`, `hasOfferedRecommendations`) are
read each in its own `try`: a failure is reported with `report()` and the field takes its empty
value (null, empty list, false), so its section is left out and the turn goes on (spec edge case).
Always-on sections read nothing, so they are never affected.

## AdvisorTurnState

| Field | Source |
| --- | --- |
| `adminName`, `hotelName` | user, `user.hotel` (the hotel the request works in) |
| `today` | hotel timezone, read once |
| `locale` | `AdvisorTurn::localeOf()` |
| `hasImage` | any attachment is an image |
| `toolChoice` | `ToolChoice` for this turn |

## ToolGroup (enum `App\Ai\Tools\Admin\ToolGroup`)

`core`, `reservations_stays`, `rooms_housekeeping`, `tasks_maintenance`,
`activities_bookings`, `guests`, `knowledge`, `recommendations`, `reports_staff`. Each case
has a one-line description used in the classifier's prompt. Membership is declared on the
`AdminToolset` entries ([contracts/advisor-tool-groups.md](contracts/advisor-tool-groups.md)).

## ToolChoice (value object `App\Ai\Tools\Admin\ToolChoice`)

| Field | Type | Meaning |
| --- | --- | --- |
| `groups` | list of `ToolGroup`, sorted, unique | groups offered; empty when `all` |
| `all` | bool | every tool offered |
| `reason` | enum: `classified`, `confirmation`, `no_group`, `fallback_error`, `fallback_timeout`, `fallback_invalid`, `fallback_low_confidence`, `image` | why |
| `classifierGroups` | list of strings or null | the classifier's raw answer, for tracing |

Rules: `core` is always in `groups` when `all` is false. `ToolChoice::all(reason)` is the only
way to build a fall-back. `toArray()` is the stored shape.

## Stored: `ai_activities.usage.tool_choice` (existing JSON column, `ai_run` entries)

```json
{
  "requests": 2, "input_tokens": 0, "output_tokens": 0, "cached_tokens": 0,
  "tool_choice": { "groups": ["core", "rooms_housekeeping"], "all": false, "reason": "classified" }
}
```

Present only on Advisor runs that went through the router. Group names and a reason only: no
message text, no cost.

## Eval turn record (spec 040 run file, additive)

`tool_choice` (same shape) on each Advisor turn; see [contracts/eval-additions.md](contracts/eval-additions.md).
