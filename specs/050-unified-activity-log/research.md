# Research: Unified Activity Log

Decisions from reading the code on 2026-12-25. No open questions remain.

## R1. One table: extend `event_log`, retire `ai_activities`

**Decision**: `event_log` becomes the only activity table. It gains nullable AI columns, a `result`, and name snapshots. `ai_activities`, its model, resource, request, controller and route are removed.

**Rationale**: `event_log` already holds staff, system and AI record changes, is append-only and tenant-scoped, and feeds the history panel. Only AI runs, refused or failed attempts and guest outreach are missing from it.

**Alternatives considered**: a database view or union over both tables (two sources, duplicates to hide on every read, poor paging); a third table (copies everything, and history would need a third reader).

## R2. One entry per AI change

**Decision**: every audited write made as the AI is stamped with category `data_change`, agent, tool, run and conversation on its own row, when it is written. `AiActionRecorder` writes an extra row only when the action was refused, failed, or changed only records that are not audited.

**Rationale**: today a successful AI write leaves an audit row and an AI row. Stamping the first removes the second without ever updating an append-only row. An action that changes three records has three entries, each found under its own record. They share a run and `context.ai.tool_call_id`.

**Consequence**: `changes_count` is dropped. The entries themselves are the count.

**Guest answers to a pitch**: one answer writes both `recommendation_outcome.*` and `pitch.accepted|declined|no_answer`. For a pitched recommendation, the outcome model skips its generic event and the outreach entry carries its field changes, so the answer appears once.

## R3. The person an AI entry acted for is its actor

**Decision**: no `acted_for` columns. For `actor_kind = ai_agent`, `actor` is already the person the AI acted for. `AiActivityRecorder` passes that person explicitly, because an outreach entry can be triggered by a signed-in staff member while the person is the guest.

During an impersonation session the actor is the super admin, with the user in `context.impersonated_user_id`, as for every audit row.

## R4. One writer

**Decision**: `EventLogger::write()` stays the only place a row is built. `AiActivityRecorder` keeps its three methods (`dataChange`, `outreach`, `run`), so its callers do not change, but they call the logger. Its rows are written even while recording is paused, as today.

`AiRun::close()` still fills in a conversation id learnt late, as a bulk query. It remains the only permitted update.

## R5. Recording the missing staff changes

**Decision**: `User`, `Team`, `TaskCategory`, `ActivityCategory`, `HotelPolicy` and `Hotel` use `RecordsEvents`. `RecordsImpersonatedWrites` and `EventLogger::recordSessionWrite()` are removed, because those models are now always recorded, including in a session.

| Risk | Handling |
| --- | --- |
| Passwords and long text | A model lists *name-only* fields. A change to one is recorded in `context.changed_fields`, never its value. `User`: `password`. `HotelPolicy`: `content` |
| Super admin platform writes would reach the hotel | These models skip their event when the signed-in user is a super admin on their own token. The `platform.*` event is still written |
| `staff_role_assigned` twice | The controller's separate call goes. `eventVerbFor()` returns `staff_role_assigned` when only the role changed; otherwise the role is a field of `user.created` or `user.updated` |
| `password_changed` twice | `PasswordController` saves without recording, then records its own event. A password-only change elsewhere (reset link) uses the same verb |
| Guest memories switch | Keeps its own `guest_memories_toggled` entry beside `settings_updated`, as today (SPEC-084) |
| Hotel settings twice | `SettingsWriter` can write hotel columns (currency, timezone, operations). It saves without recording; `settings_updated` stays the one entry |
| Registration has no actor or hotel yet | Recording is paused while the user and hotel are created, then one `hotel.registered` entry is written as the new owner |
| Deleting a team clears hotel defaults through a foreign key | The hotel really changed, so a `hotel.updated` entry is written too, now for every delete and not only in a session |

**Alternative considered**: explicit calls in each controller. Rejected: the AI tools, setup wizard and settings write the same models, and a forgotten call is silent.

## R6. Sign-ins

**Decision**: `user.signed_in`, `user.signed_out` and `user.sign_in_failed`, recorded in `AuthenticatedSessionController` against the user's home hotel. Super admins are skipped.

- A failed attempt uses the guard's last attempted user, so an unknown email records nothing. It has no actor, since nobody proved who they are; the account is the subject.
- It is written with `defer(..., always: true)`, after the response. Otherwise the extra query would make a known email answer more slowly and reveal that it exists. `always` is needed because deferred work is skipped on error responses.
- A failed second step is recorded inside the existing verify callback, reason `two_factor`. An expired or unknown challenge names no user and records nothing.
- A correct password refused because of suspension is `sign_in_failed`, result `refused`, reason `suspended`.
- Ending an impersonation session is not a sign-out of the user. It keeps its `platform.impersonation.ended` event.
- A user who is a member of several hotels appears in their home hotel's log only.

**Alternative considered**: Laravel's `Login`/`Failed` events. Rejected: `once()` fires a different set, and they do not know about two-factor or suspension.

## R7. Account-wide settings

**Decision**: an account-level `settings_updated` writes one row per hotel of the account, each with that hotel's `hotel_id`, `context.level = account`, and a shared `context.change_id`. An account with no hotel keeps one row without a hotel.

**Rationale**: today the row is stamped with whichever hotel the request works in. One row per hotel keeps the ordinary tenant scope as the only isolation rule and keeps the indexes usable.

**Alternative considered**: a `hotel_group_id` column and an OR in every read. Rejected: it needs the tenant scope lifted on the most sensitive list.

## R8. Access

**Decision**: a new `EventLogPolicy::browse()` returns `isAdmin()`. `viewAny()` keeps `history.view` for record history. No new permission.

**Rationale**: the owner chose admins only. The log belongs with users and staff roles, which CLAUDE.md already keeps out of the `Permission` enum. It shows security events, so a role must not be able to grant it.

## R9. Names of people and records

**Decision**: two snapshot columns, `actor_name` and `subject_name`, filled when the row is written.

**Rationale**: users, teams and categories are deleted for good, and a removed employee is exactly whose actions an admin looks up. It also avoids loading a dozen record types per page. Names come from the record's own columns, with no extra query. Records whose name is AI or guest text (AI insights, recommendations, guest memories, and tasks whose `created_by` is `ai` or `guest`) have no name, whoever makes the entry. Older rows have none and show type and id.

## R10. Text that must not be shown

Audit rows already store some free text written by the AI or quoting a guest: insight title and description, recommendation reason, and title, description and guest signal of tasks written by the AI or for a guest, plus `reason`, `detail` and `note` on some guest-request events.

**Decision**: the unified log leaves those values out and names them in `hidden_fields` (FR-019). Stored values and the history panel stay as they are. Two rules, applied in one class when reading:

- **By model**: a model names its own hidden fields when the entry is written, stored as names in `context.hidden_fields`. A task names its title, description and guest signal when its `created_by` is `ai` or `guest`. So a staff edit of an AI task hides the AI's text too, in both the old and new value. Insights and recommendations always name theirs.
- **By event**: a fixed list for events that store a guest's words directly (`reason`, `detail`, `note`).

Task entries written before this feature have no stored names, so their title and description are always hidden. `context.hidden_fields` is internal: neither endpoint returns it inside `context`.

## R11. Filters and choices

**Decision**: `GET /api/event-log/filters` returns the choices. Fixed sets come from enums and `HistorySubjects`. Actions, tools and staff come from the hotel's own log, using a loose index scan (a recursive query that jumps from value to value), so cost follows the number of distinct values, not rows.

A value the filters endpoint would not offer is a `422` naming the filter. A person, record, run or conversation id is checked for format only: an id of another hotel gives an empty list and confirms nothing.

`HistorySubjects` gains slugs for the record types that are recorded but have no history page. A test fails by name for any recorded type without one.

## R12. Performance (SC-004)

**Decision**: start with five indexes ([data-model.md](data-model.md)) and measure on a `_bench` database with 1 million rows in one hotel. Add an index only for a filter that misses 2 seconds, in a new migration: phases 1–4 can be released alone, so the first migration may have shipped by then.

**Rationale**: rows are written inside every audited change, so each index costs every write. Newest-first paging already serves common values quickly; only rare values risk a long scan.

Paging stays page-numbered, like every other list. Ties on `occurred_at` are ordered by `id`, which is time-ordered.

## R13. Moving existing AI entries

**Decision**: a second migration, after the one that adds the columns. It stamps existing AI audit rows from `context.ai`, copies the `ai_activities` rows that have no matching audit row, then drops the table.

A row matches when it is a succeeded `data_change` and an audit row has the same run, record and action. Without a run id, it must also be within 5 seconds.

Older answers to a pitch were stored twice under different records, and both rows are kept, because rows of an append-only log are not removed. The development database has 2 AI entries, both runs, and there is no production data. `down()` recreates the empty table and does not move rows back.

## R14. Release order

The backend removes `/api/ai-activity` in the same change that stops writing its table, so both repositories are released together. The AI activity screen is removed, not kept beside the new one; what replaces each part of it is in [contracts/activity-log-screen.md](contracts/activity-log-screen.md).
