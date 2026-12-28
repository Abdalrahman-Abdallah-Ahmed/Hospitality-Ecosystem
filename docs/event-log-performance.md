# Activity log performance (spec 050, SC-004)

**Target**: a page within 2 seconds for a hotel with 1 million entries, with any single filter.

**Measured** 2026-12-25 on a developer machine (Docker Postgres), 1,000,003 rows for one hotel,
through the HTTP kernel, three calls each, slowest shown. **Met.** No index beyond those of the
migration was needed. Re-run on a production-sized host before go-live.

| Request | Matches | Slowest |
| --- | --- | --- |
| No filter (first call of the run, cold) | 1,000,003 | 1,544 ms |
| Page 200 | 1,000,003 | 365 ms |
| `actor_id` | 25,000 | 238 ms |
| `actor_kind` common / one row | 666,667 / 1 | 211 / 518 ms |
| `event_type` common / one row | 125,000 / 1 | 140 / 139 ms |
| `subject_type` / one record | 125,000 / 20 | 209 / 137 ms |
| `result` common / one row | 1,000,002 / 1 | 180 / 210 ms |
| `from` last day / `to` oldest | 4,834 / 1 | 91 / 230 ms |
| `ai_category` common / one row | 333,333 / 1 | 150 / 211 ms |
| `ai_agent` common / one row | 333,333 / 1 | 172 / 207 ms |
| `ai_tool` common / one row | 33,334 / 1 | 203 / 95 ms |
| `ai_run_id` | 1 | 100 ms |
| `conversation_id` common / one row | 67 / 1 | 110 / 68 ms |
| `GET /api/event-log/filters` | — | 161 ms |

To repeat: create and migrate a database whose name ends in `_bench`, then
`php artisan hardening:seed-volume --events=1000000` with `DB_DATABASE` naming it.

## Platform log (spec 054, SC-004)

**Measured** 2026-12-28 the same way, with 50,001 platform rows among 1,050,004. **Met.** No index beyond the two of
the migration was needed.

| `GET /api/superadmin/event-log` | Matches | Slowest |
| --- | --- | --- |
| No filter (first call of the run, cold) | 50,001 | 1,336 ms |
| Page 1,500 | 50,001 | 210 ms |
| `account_id` / one with no entries | 100 / 0 | 96 / 43 ms |
| `actor_id` | 6,667 | 131 ms |
| `actor_kind` | 16,667 | 99 ms |
| `event_type` / one with no entries | 8,333 / 0 | 89 / 58 ms |
| `subject_type` / one record | 8,333 / 9 | 183 / 55 ms |
| `result` failed / refused | 50 / 0 | 79 / 59 ms |
| `from` last day / `to` oldest | 129 / 1,056 | 56 / 60 ms |
| `/filters` | — | 382 ms |

To repeat, add `--platform-events=50000` to the command above.
