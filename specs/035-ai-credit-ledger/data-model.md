# Data Model: AI Credit Ledger & Enforcement

**Spec**: [spec.md](spec.md) · **Research**: [research.md](research.md)

Credits are whole numbers (`bigint`). All tables use UUID keys. The credit tables have no
`hotel_id` scope trait: the ledger is account-level (D25), like `subscriptions` and `orders`;
tenant reads go through the caller's account. None of the credit tables use `SoftDeletes`;
they are append-only or caches.

## New tables

### `credit_grants`

One row per grant. Everything except `remaining` and `expired_at` is frozen after insert.

| Column | Type | Notes |
| --- | --- | --- |
| `id` | uuid | |
| `hotel_group_id` | uuid FK → hotel_groups, restrict | the account |
| `hotel_id` | uuid FK → hotels, null on delete, nullable | set only for `onboarding` |
| `source` | string | `CreditGrantSource`: `trial`, `plan_period`, `upgrade`, `topup`, `onboarding`, `manual` |
| `scope` | string | `CreditScope`: `account` (all AI) or `knowledge` (onboarding only) |
| `source_type`, `source_id` | nullable uuid morph | subscription, subscription period, order, hotel |
| `credits` | bigint ≥ 0 | granted |
| `remaining` | bigint ≥ 0 | cache, rebuilt from entries |
| `starts_at` | timestamp | |
| `expires_at` | timestamp | |
| `expired_at` | timestamp, nullable | stamped by the expiry job or an early expiry |
| `idempotency_key` | string, unique | `trial:{id}`, `period:{id}`, `upgrade:{order}`, `topup:{order}`, `onboarding:{hotel}`, `manual:{uuid}` |
| `reason` | text, nullable | manual grants (required there) |
| `created_by` | uuid FK → users, null on delete, nullable | super admin for manual; null = system |
| `created_at`, `updated_at` | | |

Indexes: `(hotel_group_id, scope, expires_at) WHERE expired_at IS NULL AND remaining > 0`
(the spend and check path); `(hotel_id) WHERE source = 'onboarding'`.

### `credit_entries` (the ledger)

Immutable: the model refuses update and delete (`Freezable`).

| Column | Type | Notes |
| --- | --- | --- |
| `id` | uuid | |
| `hotel_group_id` | uuid FK, restrict | |
| `hotel_id` | uuid FK, null on delete, nullable | who spent it (debits), whose onboarding (grants) |
| `kind` | string | `CreditEntryKind`: `grant`, `debit`, `expiry`, `repayment`, `adjustment_grant`, `adjustment_debit` |
| `credits` | bigint | signed: `+` for grants, `−` for debit, expiry, adjustment debit; repayment is stored `−` against its grant |
| `credit_grant_id` | uuid FK → credit_grants, nullable | the grant added or drawn from; null = overdraft debit |
| `debit_id` | uuid, nullable | groups the parts of one debit across grants |
| `repays_entry_id` | uuid FK → credit_entries, nullable | a repayment's overdraft entry |
| `meter_event_id` | uuid FK → meter_events, restrict, nullable | debits only |
| `feature_code` | string, nullable | the AI action (meter feature) |
| `quantity` | bigint, nullable | metered quantity |
| `rate` | integer, nullable | credits per unit used |
| `credit_rate_set_id` | uuid, nullable | the rate version used (null for trial fallback without a set) |
| `actor_id` | uuid FK → users, nullable | manual adjustments |
| `reason` | text, nullable | adjustments, early expiries |
| `occurred_at` | timestamp | |
| `created_at` | timestamp | no `updated_at` |

Constraints:
- Unique `(meter_event_id, credit_grant_id)`. With nulls distinct on Postgres, a partial unique
  index `(meter_event_id) WHERE credit_grant_id IS NULL` covers the overdraft part. Together they
  make a replayed debit fail rather than double-charge.
- Partial unique `(credit_grant_id) WHERE kind = 'expiry'`: a grant expires once.
- Check: `kind = 'debit'` ⇒ `meter_event_id IS NOT NULL`.

Indexes: `(hotel_group_id, occurred_at)`, `(hotel_group_id, hotel_id, occurred_at)`,
`(hotel_group_id, kind) WHERE kind = 'debit' AND credit_grant_id IS NULL` (overdraft lookup).

### `credit_balances`

One row per account, created with the trial grant. The lock target for every debit and grant.

| Column | Type | Notes |
| --- | --- | --- |
| `hotel_group_id` | uuid PK, FK, cascade | |
| `balance` | bigint | account scope, may be negative (cache) |
| `overdraft` | bigint ≥ 0 | unrepaid overdraft (cache) |
| `period_key` | string | the current subscription period id, or `trial:{subscription}` |
| `period_started_at` | timestamp | |
| `period_opening_balance` | bigint | balance just after the period's plan/trial grant |
| `period_granted` | bigint | account grants since period start (plan/trial grant included) |
| `alert_arm` | integer | bumped when a grant lifts the balance back above a threshold |
| `updated_at` | timestamp | |

*available in period* = `period_opening_balance + (period_granted − the period's own grant)`;
see [R10](research.md#r10-notices-at-80--and-100-).

### `credit_alerts`

| Column | Type | Notes |
| --- | --- | --- |
| `id` | uuid | |
| `hotel_group_id` | uuid FK, cascade | |
| `period_key` | string | |
| `threshold` | smallint | `80` or `100` |
| `arm` | integer | `credit_balances.alert_arm` when sent |
| `sent_at` | timestamp | |

Unique `(hotel_group_id, period_key, threshold, arm)`.

### `notifications` (Laravel standard)

`id` uuid, `type`, `notifiable_type` + `notifiable_id` (uuid morph), `data` json, `read_at`,
timestamps. Index `(notifiable_type, notifiable_id, read_at)`. Users see their own rows only.

## Changed tables

### `orders` (new migration; the shipped one is not edited)

| Column | Type | Notes |
| --- | --- | --- |
| `topup_pack_id` | uuid FK → topup_packs, restrict, nullable | `kind = topup` only |
| `topup_terms` | json, nullable | `{credits, validity_months, name}` copied from the pack |

A top-up order has no `order_lines`.

## Enums

| Enum | Cases |
| --- | --- |
| `CreditGrantSource` (new) | `trial`, `plan_period`, `upgrade`, `topup`, `onboarding`, `manual` |
| `CreditScope` (new) | `account`, `knowledge` |
| `CreditEntryKind` (new) | `grant`, `debit`, `expiry`, `repayment`, `adjustment_grant`, `adjustment_debit` |
| `OrderKind` | + `topup` |
| `KnowledgeDocumentFailure` | + `credits_exhausted` |
| `ProactiveSkipReason` | + `credits_exhausted` |

`MeterFeature::isKnowledgeWork()` (new helper): `embeddings_generated`, `knowledge_pages_read`.

## Models

| Model | Notes |
| --- | --- |
| `CreditGrant` | `HasUuids`; `credits`, `source`, `scope`, dates cast; not mass-assignable for `remaining`, `expired_at`; `scopeSpendable($at)` = unexpired with remaining > 0 |
| `CreditEntry` | `HasUuids`, `Freezable` (no update, no delete), `Filterable` for the history index |
| `CreditBalance` | primary key `hotel_group_id`, no `created_at` |
| `CreditAlert` | |
| `HotelGroup` | `creditBalance()`, `creditGrants()`, `creditEntries()` |
| `Order` | `topupPack()`; `topup_terms` cast to array |

## State and rules

**Grant lifecycle**: `spendable` (remaining > 0, `expires_at` > now) → `spent` (remaining = 0)
or → `expired` (`expired_at` set, one expiry entry for what was left). A grant never comes back.

**Balance invariants** (checked by the rebuild and a test over every account):
1. `grant.remaining = grant.credits − Σ |entries drawn from it|` (debit, expiry, repayment,
   adjustment debit).
2. `balance.balance = Σ remaining of spendable account-scope grants − balance.overdraft`, once
   expiries are processed. Before they are, the check path ignores grants past `expires_at`.
3. `balance.overdraft = Σ |overdraft debits| − Σ |repayments|` ≥ 0.
4. Σ `credits` of every entry of the account outside the knowledge scope, excluding
   repayments, equals `balance.balance` once expiries are processed.

**Spend order** (R5): knowledge onboarding grant of the spending hotel (knowledge features
only) → current plan/trial grant → other account grants by `expires_at`, `created_at` →
overdraft.

**Refusal** (R6): the outermost AI context is refused when
`Σ remaining of spendable account grants − overdraft ≤ 0`, unless the run is knowledge work and
the hotel's onboarding grant is spendable.
