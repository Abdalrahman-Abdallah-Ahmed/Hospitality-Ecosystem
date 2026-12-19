# Quickstart: validating the Free plan

## Prerequisites

```bash
docker compose -f .postgres/compose.yaml up -d
php artisan migrate:fresh --seed     # seeds Starter, Pro and Free (100 credits, 1 hotel, 30 rooms, concierge)
```

## Tests

```bash
php artisan test tests/Feature/Billing --parallel --processes=4
php artisan test tests/Feature/AiPlatform tests/Feature/Concierge tests/Feature/Recommendations
php artisan test tests/Feature/Rooms tests/Feature/ImportExport tests/Feature/Core tests/Feature/Superadmin
composer test                        # includes CreditsNeverBlockTest, SubscriptionRouteInventoryTest unchanged
```

## Scenarios (each a feature test)

| # | Scenario | Expected |
| --- | --- | --- |
| 1 | Trial past its end, Free published, run `AdvanceSubscriptionsJob` | state `free`, period with no order, 100-credit grant, trial grant expired, owner notice, `billing.moved_to_free` |
| 2 | Same with no Free published | state `expired` (unchanged behaviour) |
| 3 | Free account: create reservation, check-in, task | all succeed |
| 4 | Free account month end | new period, new grant, no order, never grace |
| 5 | Free account: advisor turn, insights request | `402 not_in_plan`, no credit debit, AI run refused `not_in_plan` |
| 6 | Free account: guest WhatsApp message | concierge replies, no pitch (`not_in_plan` gate), credits debited |
| 7 | Free account: proactive trigger | no message |
| 8 | Free → choose Pro → pay | state `active`, Free grant expired, Pro credits granted |
| 9 | Pro → choose Free | `202`, cancelled at period end, then `free` |
| 10 | Pro with 45 rooms → choose Free | `422 plan_limit` |
| 11 | Cancelled Pro with 45 rooms at period end | `expired` |
| 12 | Trial/Free with 30 rooms: add room, setup apply, import row with new room | `422 plan_limit` / row error |
| 13 | Super admin publishes Free v2 (80 credits) | Free accounts get 80 at next month |
| 14 | Free account buys top-up | order created; credits usable by the concierge only |
| 15 | Another account's rooms never count toward the limit | isolation |
