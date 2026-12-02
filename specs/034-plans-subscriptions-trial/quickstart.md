# Quickstart: validating Plans, Subscriptions & Trial

## Prerequisites

```bash
docker compose -f .postgres/compose.yaml up -d
php artisan migrate --seed
```

Tests live in `tests/Feature/Billing/` (new module folder) plus the invariant tests named below.

## Test runs

```bash
php artisan test tests/Feature/Billing --parallel --processes=4          # the feature
php artisan test tests/Feature/Superadmin tests/Feature/AiPlatform         # margin, account list
php artisan test tests/Feature/Concierge                                   # guest reply when expired
composer test                                                              # before commit: migrations and invariants
```

A run reporting zero tests is a failure.

## Scenarios to see pass

| # | Scenario | Spec | Where |
| --- | --- | --- | --- |
| 1 | Register → `GET /api/subscription` is `trial`, 14 days, trial allowance | US1-1 | `SubscriptionTrialTest` |
| 2 | Super admin creates an account → trial; adding a 2nd hotel → `422 trial_hotel_limit`; raise limit to 3 → 2nd and 3rd created, 4th refused | US1-4/5/6 | `TrialHotelLimitTest` |
| 3 | Owner chooses a plan for hotels of 12 and 45 rooms → `201`, pending choice, amount = band 1 + band 2 + 14 % VAT, still `trial` | US2 | `PlanChoiceTest` |
| 4 | Super admin marks it paid → `active`, period = paid moment + 1 month, `SubscriptionPeriodStarted` dispatched | US2-1a | `PlanChoiceTest` |
| 5 | Choose again before paying → first amount voided by an adjustment | US2-1b | `PlanChoiceTest` |
| 6 | Non-owner admin `POST /subscription/plan` → `403`; employee `GET /subscription` → `403` | US2-4/5 | `SubscriptionAuthorizationTest` |
| 7 | Travel past trial end, run `AdvanceSubscriptionsJob` → `expired`; `POST /api/reservation` → `402 subscription_inactive`; `GET /api/reservation` → `200`; logout works | US3 | `ReadOnlyAccountTest` |
| 8 | Expired account: guest WhatsApp message → `UNAVAILABLE_REPLY`, no provider call, inbound stored, AI run `refused` / `subscription_inactive` | US3-5 | `ReadOnlyAccountTest` (agent faked, asserts no call) |
| 9 | Trial reminders at 3 days, 1 day, ended — each once across repeated job runs | US3-6 | `SubscriptionLifecycleJobTest` |
| 10 | Upgrade halfway → `upgrade` amount = (new − old) × ½ per hotel; `SubscriptionUpgraded` with full credit difference, valid 12 months; period end unchanged | US4-1/5 | `PlanChangeTest` |
| 11 | Downgrade → `202`, nothing changes; cancel it; schedule again; renewal applies the smaller plan's current version | US4-2/3/4 | `PlanChangeTest` |
| 12 | Renewal: new period from old end; room count 28 → 33 billed at band 2 next period; job run twice → one period, one amount | US5 | `SubscriptionLifecycleJobTest` |
| 13 | Anchor 31 Jan → periods end 28 Feb, 31 Mar; missed runs catch up in order | Edge | `BillingPeriodTest` |
| 14 | Hotel added mid-period → prorated `hotel_added` amount; hotel removed → no refund | US5-3/4 | `SubscriptionLifecycleJobTest` |
| 15 | Cancel → `cancelled`, service to period end; resume; or expire after end | US6 | `CancellationTest` |
| 16 | Edit a published plan → new version; existing subscriber renews at old terms; migrate → next renewal uses new | US7-1/2 | `PlanCatalogueTest` |
| 17 | Custom terms → only that account's amounts change; owner `POST /subscription/plan` → `409 custom_terms`; cancel still works | US7-4, FR-018a | `CustomTermsTest` |
| 18 | Impersonating super admin `POST /api/subscription/plan` → refused | US7-6 | `SubscriptionAuthorizationTest` |
| 19 | Margin: amount 3000 EGP net, rate set → revenue in EGP and USD; no rate → null `no exchange rate`; trial → null | US8 | `tests/Feature/AiPlatform/AiCostAttributionTest` |
| 20 | Account A's admin cannot read account B's subscription or amount (`404`) | FR-032 | `tests/Feature/Invariants/TenantIsolationTest` dataset |

Invariant tests that must stay green and gain entries: `SubscriptionRouteInventoryTest` (new),
`EntryPointInventoryTest` / `tests/Inventory/entry_points.php` (new routes and the job),
`QueueLaneTest`, `SuperAdminDeniedOnTenantRoutesTest`, `CostVisibilityTest`,
`CrossTenantRouteTest`.

## Manual check (optional)

```bash
composer dev
# register through the API, then:
php artisan tinker --execute="App\Models\Subscription::first()->update(['trial_ends_at' => now()->subMinute()]);"
php artisan schedule:run   # or dispatch AdvanceSubscriptionsJob
# a POST to /api/reservation now answers 402
```
