# Quickstart: validating AI Credit Ledger & Enforcement

**Spec**: [spec.md](spec.md) · **Contracts**: [credits-api.md](contracts/credits-api.md),
[superadmin-credits-api.md](contracts/superadmin-credits-api.md)

## Prerequisites

```bash
docker compose -f .postgres/compose.yaml up -d     # hospitality-postgres with pgvector
php artisan config:clear
php artisan migrate --seed                          # dev DB; seeded accounts get trial + onboarding grants
```

Tests run against the testing database from `phpunit.xml`; nothing else is needed.

## Test runs

```bash
php artisan test tests/Feature/Billing --parallel --processes=4      # ledger, grants, top-ups, notices
php artisan test tests/Feature/AiPlatform tests/Feature/Concierge tests/Feature/Knowledge tests/Feature/Recommendations
composer test                                                        # with the invariants, before a commit
```

A run reporting zero tests is a failure.

## Scenarios and where they are proven

| # | Scenario | Expected | Test file |
| --- | --- | --- | --- |
| 1 | Register → trial | One `trial` grant = `billing.trial_credit_allowance`, expires at `trial_ends_at`; a balance row | `Billing/CreditGrantTest.php` |
| 2 | Hotel created | `onboarding` grant, `knowledge` scope, 500 credits, 12 months | `Billing/OnboardingAllowanceTest.php` |
| 3 | Guest reply (rate 1) + recommendation (rate 2) | Balance 197, three entries; replaying the meter idempotency key adds nothing | `Billing/CreditDebitTest.php` |
| 4 | Plan activates mid-trial | Trial grant expired at activation; `plan_period` grant = included credits | `Billing/CreditGrantTest.php` |
| 5 | Upgrade | `upgrade` grant of the difference, 12 months | `Billing/CreditGrantTest.php` |
| 6 | Spend order: 100 plan + 500 top-up, spend 120 | Plan 0, top-up 480; knowledge work spends onboarding first | `Billing/CreditSpendOrderTest.php` |
| 7 | Overdraft: balance 1, action costs 2 | Balance −1; next grant writes a repayment of 1 | `Billing/CreditSpendOrderTest.php` |
| 8 | Expiry job | One expiry entry for exactly the remainder; running twice adds nothing | `Billing/CreditExpiryTest.php` |
| 9 | Balance 0: advisor | `402 credits_exhausted`, refused AI run, no provider call (`Ai::fake` asserts nothing sent) | `AiPlatform/AiAdvisorCreditsTest.php` |
| 10 | Balance 0: guest WhatsApp ×2 within 24 h | One fixed reply, one escalation with both messages, no AI call, no debit | `Concierge/WhatsAppCreditsExhaustedTest.php` |
| 11 | Balance 0: insights, recommendations, memory jobs | End without retry, refusal recorded | `Billing/OptionalAiRefusalTest.php` |
| 12 | Balance 0, onboarding left / used up | Indexing runs on onboarding / fails `credits_exhausted`; reindex after a grant works | `Knowledge/KnowledgeCreditsTest.php` |
| 13 | Balance 0: proactive message | Skipped `credits_exhausted`, nothing sent | `Recommendations/ProactiveCreditsTest.php` |
| 14 | Balance 0: never-blocked list | Every listed route succeeds | `Invariants/CreditsNeverBlockTest.php` |
| 15 | 80 % and 100 % | Owner and each admin: one mail and one database notification per threshold; no repeat; re-armed by a grant and by a new period | `Billing/CreditAlertTest.php` |
| 16 | In-app list | Own notifications only, unread count, mark one / all read; impersonation can't mark read | `Core/NotificationControllerTest.php` |
| 17 | Top-up | Owner `201` order, no credits; mark paid → one grant; second confirm no-op; trial `409`; admin `403` | `Billing/TopupPurchaseTest.php` |
| 18 | Admin with partial hotel reach | Total shown; other hotel's debits, usage and onboarding hidden; `complete: false` | `Billing/CreditVisibilityTest.php` |
| 19 | No cost leaks | No `cost`, `usd`, `exchange`, `rate` key in any hotel credit response | `Billing/CreditVisibilityTest.php` |
| 20 | Super admin adjust / reconcile | Grant and debit with reason and actor; below-zero `422`; a dropped debit appears as `meter_without_debit`; cache equals rebuild | `Superadmin/CreditAdministrationTest.php` |
| 21 | Isolation | Another account's credits, entries, notifications are invisible / `404` | `Invariants/TenantIsolationTest.php` |
| 22 | Rebuild invariant | For every seeded account, cached balance and remaining = rebuild | `Billing/CreditLedgerRebuildTest.php` |

## Manual check against a dev server

```bash
composer dev
# as the seeded owner (X-API-KEY + bearer token):
GET  /api/credits                     # trial balance and onboarding allowance
POST /api/subscription/topups         # 409 subscription_not_active while in trial
GET  /api/notifications
# as the seeded super admin:
POST /api/superadmin/accounts/{account}/credits/adjustments   {"credits": -200, "reason": "test"}
GET  /api/superadmin/accounts/{account}/credits/reconciliation?from=2026-12-01&to=2026-12-31
```

Then ask the admin advisor something: it answers `402 credits_exhausted` once the balance is 0.
