# Latest changes — 2026-12-01

## Plans, subscriptions and the trial (spec 034)

Every account now has a subscription. New accounts start a **14-day trial** with one hotel. The owner picks a plan, which starts once its first order is paid. An account whose trial ends unpaid becomes **read-only**.

### Breaking: every hotel write can answer `402`

While an account is read-only, every `POST`, `PUT`, `PATCH` and `DELETE` on the hotel routes answers:

```json
{
  "message": "Your subscription has ended. Choose a plan to continue.",
  "code": 402,
  "body": { "reason": "subscription_inactive", "state": "expired" }
}
```

Clients must treat `402` as "send the owner to the plan screen", not as a permission error. Reads, exports, `GET /api/user`, logout, `POST /api/subscription/plan` and voucher generation keep working. AI stops for the account: guests get the fixed "can't answer right now" WhatsApp reply, and no proactive messages go out.

### Breaking: hand-filled contract value removed

- `hotel_groups.contract_value_monthly` is dropped. Super admins can no longer send it, and it no longer appears anywhere.
- `GET /api/superadmin/ai-cost`: each account's `contract_value` is replaced by `revenue` (`amount_minor`, `currency`, `net_of_vat`), `exchange_rate` and `revenue_usd`. `margin_basis` is now `"subscription orders, apportioned by time"`. Margin is no longer limited to whole calendar months; it is `null` when no order covers the range or no exchange rate is recorded.
- The margin alert log from `FlagAiCostOverrunsJob` carries `month_to_date_revenue_usd` and `share_of_revenue_pct` instead of `contract_value_usd` and `share_of_contract_pct`.

### Breaking: a trial account holds one hotel

`POST /api/superadmin/accounts/{account}/hotels` answers `422` with `body.reason = "trial_hotel_limit"` for a trial account that already has its limit (1 by default). Raise it with `PUT /api/superadmin/accounts/{account}/subscription/trial-hotel-limit`.

### New hotel endpoints

`GET /api/subscription`, `GET /api/plans`, `POST /api/subscription/plan`, `DELETE /api/subscription/scheduled-change`, `POST /api/subscription/cancel`, `POST /api/subscription/resume`, `GET /api/subscription/orders`, `GET /api/subscription/orders/{order}`. See [subscriptions-api-documentation.md](subscriptions-api-documentation.md).

### New super-admin endpoints

The plan catalogue, credit-rate sets, top-up packs, exchange rates, each account's subscription, orders, manual payment and adjustments; `filter[subscription_state]` and `filter[plan_id]` on `GET /accounts`, with a `subscription` summary on each account. See [superadmin-billing-api-documentation.md](superadmin-billing-api-documentation.md).

### Operations

- New migrations (`2026_12_01_000001` to `000008`). Run `php artisan migrate`, then `php artisan db:seed --class=BillingSeeder` to start trials for existing accounts.
- New scheduled job `AdvanceSubscriptionsJob`, every 15 minutes on the `default` lane: trial reminders, expiry and renewal. No new worker.
- New config `config/billing.php` (`BILLING_TRIAL_DAYS`, `BILLING_TRIAL_CREDIT_ALLOWANCE`, `BILLING_TRIAL_HOTEL_LIMIT`, `BILLING_VAT_RATE`).
- Set an EGP exchange rate (`POST /api/superadmin/exchange-rates`) so margin reports work.
