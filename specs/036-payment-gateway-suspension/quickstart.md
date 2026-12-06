# Quickstart: validating Payment Gateway Contract & Billing Suspension

## Prerequisites

```bash
docker compose -f .postgres/compose.yaml up -d
php artisan migrate --seed          # dev DB only; tests use their own database
php artisan config:clear
```

The gateway is `none` by default. Tests switch to the fake driver with
`config(['billing.gateway.driver' => 'fake'])`.

## Test runs

```bash
php artisan test tests/Feature/Billing --parallel --processes=4
php artisan test tests/Feature/Superadmin tests/Feature/AiPlatform tests/Feature/Core
composer test                       # full run with the invariants, before a commit
```

A run that reports zero tests is a failure.

## Scenarios and the tests that prove them

| # | Scenario | Expected | Test (in `tests/Feature/Billing/` unless named) |
| --- | --- | --- | --- |
| 1 | Owner of a trial with a pending first order pays by checkout; fake sends `payment_succeeded` | `active`, period credits granted, one payment, attempt `succeeded` | `OrderCheckoutTest` |
| 2 | Same success event sent three times; one with a bad signature | one payment, one confirmation; bad one `400`, nothing stored | `GatewayWebhookTest` |
| 3 | `payment_failed` after `payment_succeeded` for the same attempt | order stays paid | `GatewayWebhookTest` |
| 4 | Event amount ≠ order total; event for an unknown order | `mismatch` / `unmatched`, order unpaid, platform alert | `GatewayWebhookTest` |
| 5 | Driver `none`: owner asks to pay | `422 online_payment_unavailable`; webhook route `404` | `OrderCheckoutTest` |
| 6 | Non-owner admin pays; impersonation session pays | `403`; refused by `not_impersonating` | `PaymentAuthorizationTest` |
| 7 | Renewal order unpaid; travel 7 days; run `EnforceBillingStandingJob` | `grace`, `grace_ends_at` = due + 14 d, notice to owner and admins | `BillingStandingTest` |
| 8 | Saved method, fake declines the automatic charge | `grace` at once, `due_at` = failure time, owner mailed + in-app, no second attempt even when the job runs again | `AutomaticChargeTest` |
| 9 | Grace reminders at 7 d and 1 d | each sent once; a late first run sends only the closest | `BillingStandingTest` |
| 10 | Grace ends unpaid | `billing_suspended`; write → `402 billing_suspended`; advisor refused; login and reads work; manual `suspended_at` untouched | `BillingSuspensionTest` |
| 11 | Pay the only overdue order (gateway, then again by hand on another account) | `active` in the same request; `restored` notice | `BillingRestoreTest` |
| 12 | Two overdue orders, pay one | state unchanged | `BillingRestoreTest` |
| 13 | Manual + billing suspension, then payment | billing lifts, manual stays (login refused) | `BillingRestoreTest` |
| 14 | Suspended across a period end, then paid | no renewal while suspended; new period from the lift date with a new order | `BillingRestoreTest` |
| 15 | Suspended 60 days | `expired`; choosing a plan → `409 overdue_orders`; void the orders → choosing works | `BillingSuspensionTest` |
| 16 | Super admin records a bank transfer | payment with method, reference, received date, actor; effects follow; same reference again no change | `Superadmin/ManualPaymentTest` |
| 17 | Super admin extends grace with a reason | later `grace_ends_at`; event log entry; earlier date refused | `Superadmin/BillingOverdueTest` |
| 18 | Top-up in `grace` / `billing_suspended` | allowed / refused | `TopupPurchaseTest` |
| 19 | Refund and dispute events | stored, linked, alerted; order stays paid, no state change | `GatewayWebhookTest` |
| 20 | Hotel payment responses | no provider, token, fee or payload keys | `PaymentVisibilityTest` |
| 21 | Both drivers against the shared contract | same contract tests pass for `none` (unavailable) and `fake` | `PaymentGatewayContractTest` |

## Invariants touched

- `SubscriptionRouteInventoryTest`: the pay and payment-method routes opt out of
  `subscription_active`.
- `EntryPointInventoryTest` / `tests/Inventory/entry_points.php`: the webhook route,
  `ProcessGatewayEventJob`, `ChargeOrderJob`, `EnforceBillingStandingJob`.
- `QueueLaneTest`, `JobTenantIsolationTest`: the three jobs (lane `default`, cross-account
  with a reason).
- `CrossTenantRouteTest` / `TenantIsolationTest`: another account's order, payments and
  method are `404` / invisible.
- `SuperAdminDeniedOnTenantRoutesTest`: new tenant routes refuse a super admin's own token.

## Manual check (dev)

With `BILLING_GATEWAY_DRIVER=fake` in the dev `.env`, a super admin can walk an account
through `grace` and `billing_suspended` by creating an adjustment order and running
`php artisan schedule:test` after moving `due_at` back; recording a manual payment must bring
it back to `active` at once.
