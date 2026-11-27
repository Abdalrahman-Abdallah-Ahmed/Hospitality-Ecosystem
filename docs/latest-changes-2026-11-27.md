# Latest changes — 2026-11-27

## AI cost is reported in USD only

**Breaking.** `GET /api/superadmin/ai-cost` no longer converts anything to EUR. Providers bill in USD, cost is stored in USD, and the contract value is now recorded in USD, so every amount in the response is USD and no exchange rate is involved.

### Changed on `GET /api/superadmin/ai-cost`

| Before | Now |
| --- | --- |
| `currency_note` object (`costs_stored_in`, `usd_per_eur`, `converted_at`, `source`) | `currency: "USD"` |
| `accounts[].ai_cost_eur` | Removed. Use `ai_cost_usd` |
| `accounts[].cost_per_call_eur` | `accounts[].cost_per_call_usd` |
| `accounts[].retry_cost_eur` | `accounts[].retry_cost_usd` |
| `accounts[].by_capability.*.ai_cost_eur` | Removed. Use `ai_cost_usd` |
| `accounts[].contract_currency` | Removed. `contract_value` and `gross_margin` are USD |
| `unattributed.ai_cost_eur` | Removed. Use `unattributed.ai_cost_usd` |
| `by_trigger`, `by_model`, `by_hotel` values in EUR | Same keys, values in USD |
| `notes` starts with `FX at 1.09 USD/EUR (…)` | `notes` starts with `All amounts are USD.` |

A margin is no longer withheld for an unknown contract currency. It is still `null` when no contract value is recorded or the range is not a whole calendar month.

### Removed

- The `hotel_groups.contract_currency` column. `contract_value_monthly` is in USD.
- The `ai_cost.fx` config (`AI_COST_USD_PER_EUR`, `AI_COST_FX_NOTE`). Remove them from your `.env` if set.
- The `ai_model_prices` table. Rates live in `config/ai-pricing.php`.

The margin-alert log entry from `FlagAiCostOverrunsJob` now carries `month_to_date_cost_usd` and `contract_value_usd` instead of `month_to_date_cost`, `contract_value` and `currency`.

A hotel's `default_currency` (what its guests pay in) is unchanged and unrelated.

### What the frontend needs to change

| Today | Change to |
| --- | --- |
| Shows `ai_cost_eur`, `cost_per_call_eur`, `retry_cost_eur` | Show `ai_cost_usd`, `cost_per_call_usd`, `retry_cost_usd` with a `$` sign |
| Labels the `by_trigger` / `by_model` / `by_hotel` values and margin as EUR | Label them USD |
| Reads `currency_note.usd_per_eur` or `contract_currency` | Drop it; read `currency` if a label is needed |

Details: [ai-cost-attribution-api-documentation.md](ai-cost-attribution-api-documentation.md#response).
