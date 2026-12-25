# Data Model: Unified Activity Log

Two migrations: `2026_12_26_000001_extend_event_log.php` adds the columns and indexes; `2026_12_26_000002_move_ai_activities_to_event_log.php` carries the AI rows over and drops their table. No shipped migration is edited.

## `event_log`: changes

| Column | Type | Notes |
| --- | --- | --- |
| `subject_type`, `subject_id` | now nullable | An AI run or a refused action has no record |
| `subject_name` | string(255), nullable | Snapshot ([R9](research.md#r9-names-of-people-and-records)) |
| `actor_name` | string(255), nullable | Snapshot |
| `result` | string(16), default `succeeded` | `EventResult`: `succeeded`, `refused`, `failed` |
| `ai_category` | string(32), nullable | `AiActivityCategory`; null when the AI did not act |
| `ai_agent` | string(32), nullable | `AiAgentName` |
| `ai_tool` | string(255), nullable | Tool or job name |
| `ai_run_id` | uuid, nullable | Also set on non-AI rows written during a run |
| `conversation_id` | string(36), nullable | Package table, no foreign key |
| `ai_trigger_kind` | string(32), nullable | Runs only |
| `ai_usage` | json, nullable | Runs only: requests, tokens, tool choice, guardrails. Never cost |

Unchanged: `hotel_id`, `event_type`, `actor_type`, `actor_id`, `actor_kind`, `changes`, `context`, `evidence_level`, `reason`, `occurred_at`. `context.ai` is still written, because the history contract documents it.

### Indexes added

| Index | Serves |
| --- | --- |
| `(hotel_id, occurred_at, id)` | Default list, dates, common values |
| `(hotel_id, actor_type, actor_id, occurred_at)` | Person filter, staff choices |
| `(hotel_id, subject_type, occurred_at)` | Record type filter |
| `(hotel_id, ai_tool)` where not null | Tool filter and choices |
| `(ai_run_id)` where not null | Run filter, late conversation id |
| `(hotel_id, conversation_id)` where not null | Conversation filter |

Existing indexes serve the action filter and a specific record. Any other index is decided by measurement ([R12](research.md#r12-performance-sc-004)).

## Entry kinds

| Entry | `event_type` | Record | `actor_kind` | `ai_category` |
| --- | --- | --- | --- | --- |
| Staff change | `reservation.updated` | the record | `user` | null |
| System change | `recommendation.expired` | the record | `system` | null |
| AI change | `booking.created` | the record | `ai_agent` | `data_change` |
| AI refused or failed | `refused`, `failed` | none | `ai_agent` | `data_change` |
| Guest outreach | `pitch.offered`, `proactive.sent` | recommendation, message | `ai_agent` | `guest_outreach` |
| AI run | `run.completed` | none | `ai_agent` | `ai_run` |
| Sign-in, sign-out | `user.signed_in`, `user.signed_out` | the user | `user` | null |
| Failed sign-in | `user.sign_in_failed` | the user | `user`, no actor | null |
| Account-wide setting | `hotel_group.settings_updated` | the account | `user` | null |

An AI run's row keeps the run's id as its own `id`.

## Newly recorded models

| Model | Fields with values | Names only |
| --- | --- | --- |
| `User` | name, email, role, phone_number, team_id, staff_role_id | password |
| `Team` | name, description, is_active | |
| `TaskCategory` | team_id, name, description | |
| `ActivityCategory` | name, slug, description | |
| `HotelPolicy` | title, category, keywords, is_active | content |
| `Hotel` | name, slug, timezone, currency, country_code, city, address, email, phone, whatsapp_number, is_active, housekeeping, maintenance, inspection and guest-memory columns | |

Two-factor secrets, recovery codes and remember tokens appear in neither column. A `deleted` entry keeps the record's name in `subject_name`.

## Rules

- Rows are never updated or deleted through the model. The only update is the late conversation id.
- `context.hidden_fields` holds the names of fields the unified log must not show ([R10](research.md#r10-text-that-must-not-be-shown)).
- `hotel_id` always names the hotel whose log shows the row. A null `hotel_id` is a platform row, visible to no hotel.
- An update that changes no recorded field writes nothing.

## Removed

- Table `ai_activities`, after its rows are carried over ([R13](research.md#r13-moving-existing-ai-entries)).
- `AiActivity`, `AiActivityResource`, `AiActivityIndexRequest`, `AiActivityController`.
- `RecordsImpersonatedWrites`, `EventLogger::recordSessionWrite()`.
- `AiActivityResult` is renamed `EventResult`, since sign-ins use it too.
