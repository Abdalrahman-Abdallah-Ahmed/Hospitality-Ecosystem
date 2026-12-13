# Quickstart: Validating Spec 041

## Prerequisites

- Postgres container up: `docker compose -f .postgres/compose.yaml up -d`
- `php artisan config:clear` if a test run reports cached config
- For eval runs: the eval model keys set as in [docs/ai-evaluation.md](../../docs/ai-evaluation.md).
  Eval runs call the real model and cost money (about US$0.25 a full run).

## 1. Feature and invariant tests (no model calls)

```bash
php artisan test tests/Feature/AiPlatform --parallel --processes=4
php artisan test tests/Feature/Concierge --parallel --processes=4
php artisan test --filter=PromptSectionInventoryTest
```

Expected: section tests pass both branches; router tests show the subset, fall-back,
confirmation and sticky behaviour ([contracts/advisor-tool-groups.md](contracts/advisor-tool-groups.md));
delete-confirmation tests pass in English and Arabic.

## 2. Look at what a turn sends

```bash
php artisan eval:run --agent=advisor --case=advisor-route-housekeeping
```

Open the run file under the results folder: the turn's `tool_choice` names `core` and
`rooms_housekeeping`, the captured tool list is short, and the captured instructions start with
the always-on sections and end with the admin's name and date.

## 3. Compare with the baseline

```bash
php artisan eval:run
php artisan eval:compare evals/baselines/advisor.json <new run>
php artisan eval:compare evals/baselines/concierge.json <new run>
```

Pass when:

- no case goes from passed to failed (SC-001);
- "Input tokens per turn" shows the Advisor at −40% or better (SC-002) and the Concierge at
  −15% or better (SC-003);
- cost per run is printed for both and is lower (SC-004);
- every new delete case passes (SC-007).

If the Concierge is short of −15% after phase 2, stop and ask (research R8).

## 4. Store the new baseline

Only after the comparison has been reviewed (FR-022), mark the run as the baseline as described
in `docs/ai-evaluation.md`, and commit it with the change.

## 5. Live check

Send one Advisor chat message through the API in a dev hotel, then read
`GET /api/ai-activity` (the `ai_run` entry): its `usage.tool_choice` names the groups.
