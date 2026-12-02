# Data Model: Plans, Subscriptions & Trial

One migration per table group, dated `2026_12_01_0000NN`. UUID keys (`HasUuids`), explicit
`$fillable` and `$casts`. None of these tables is hotel-scoped (`BelongsToHotel` is not used):
billing belongs to the account. Isolation comes from always reading through the caller's
account (R13). Amounts are integer minor units (R5).

**No SoftDeletes, except `plans`.** This is a deliberate exception to the model convention
in CLAUDE.md. Orders, order lines and periods are append-only evidence behind payments (frozen
by `Freezable`, corrected by new rows). Plan versions, credit-rate sets and exchange rates are
frozen once in use and referenced with `restrictOnDelete`. A subscription lives as long as its
account. None has a delete path, so a soft-delete column would only invite one.

## Catalogue (super admin only)

### `credit_rate_sets`

| Column | Type | Notes |
| --- | --- | --- |
| id | uuid | |
| version | int, unique | 1, 2, 3… |
| rates | jsonb | `{ "<meter feature code>": <credits int ≥ 0>, "whatsapp_outbound": <int> }` |
| published_at | timestamp, null | Immutable once set (model refuses updates) |
| timestamps | | No soft delete |

Validation: every key is a `MeterFeature` cost-driver code or `whatsapp_outbound`; every value
is a non-negative integer. A set that a published plan version references cannot change.

### `plans`

| Column | Type | Notes |
| --- | --- | --- |
| id | uuid | |
| code | string, unique | `starter`, `pro`… |
| name, description | string, text | |
| status | string | `PlanStatus`: `draft` → `published` → `retired` |
| current_version_id | uuid, null, fk `plan_versions` | Offered to new subscribers |
| timestamps, deleted_at | | Soft delete only while `draft` with no versions in use |

### `plan_versions`

| Column | Type | Notes |
| --- | --- | --- |
| id | uuid | |
| plan_id | uuid fk | |
| version | int | unique `(plan_id, version)` |
| currency | char(3) | `EGP` first (FR-033) |
| billing_interval | string | `month` only (`BillingInterval` enum) |
| included_credits | int ≥ 0 | Per period |
| credit_rate_set_id | uuid fk | |
| bands | jsonb | `[{ "min_rooms": 0, "max_rooms": 30, "fee_minor": 150000 }, …, { "min_rooms": 101, "max_rooms": null, "fee_minor": … }]` |
| published_at | timestamp, null | Immutable once set |
| timestamps | | |

Validation (FR-002): bands sorted, first `min_rooms` = 0, each `min_rooms` = previous
`max_rooms` + 1, only the last has `max_rooms = null`, every `fee_minor` ≥ 0. Editing a
published plan creates version *n+1* as a draft; publishing it moves `plans.current_version_id`.

### `topup_packs`

| Column | Type | Notes |
| --- | --- | --- |
| id | uuid | |
| name | string | |
| credits | int > 0 | |
| price_minor | bigint ≥ 0 | Net of VAT |
| currency | char(3) | |
| validity_months | int | 12 (D24) |
| status | string | `draft`, `published`, `retired` |
| timestamps | | Purchase, and the price snapshot at purchase, are SPEC-111 |

### `exchange_rates`

| Column | Type | Notes |
| --- | --- | --- |
| id | uuid | |
| currency | char(3) | |
| usd_per_unit | decimal(18,8) > 0 | |
| effective_from | date | unique `(currency, effective_from)` |
| created_by | uuid fk users | |
| timestamps | | Append-only; the rate for a date is the latest `effective_from` ≤ that date |

## Subscriptions

### `subscriptions`

| Column | Type | Notes |
| --- | --- | --- |
| id | uuid | |
| hotel_group_id | uuid fk, **unique** | One per account (FR-009) |
| state | string | `SubscriptionState` (below) |
| plan_version_id | uuid fk, null | Null in a trial that never had a plan |
| terms | jsonb, null | Snapshot (FR-010): `{ plan_code, plan_version, currency, bands, included_credits, credit_rate_set_id, credit_rate_set_version, credit_rates, custom: bool }` |
| has_custom_terms | bool | Denormalised from `terms.custom`, for the `409` check and the super-admin filter |
| trial_ends_at | timestamp, null | |
| trial_credit_allowance | int | From config at trial start |
| trial_hotel_limit | int | Config default 1; super admin may raise (FR-015a) |
| trial_reminders_sent | jsonb | `["3d","1d","ended"]` as they go out (FR-016) |
| period_anchor_at | timestamp, null | Set at activation (R6) |
| current_period_id | uuid fk, null | |
| pending_plan_version_id | uuid fk, null | Choice awaiting first payment (R4) |
| pending_terms | jsonb, null | |
| pending_order_id | uuid fk, null | |
| scheduled_plan_version_id | uuid fk, null | Downgrade at renewal (FR-020) |
| migrate_to_plan_version_id | uuid fk, null | Super-admin migration at renewal (US7-2) |
| cancel_at_period_end | bool | (FR-021) |
| cancelled_at | timestamp, null | |
| expired_at | timestamp, null | |
| timestamps | | No soft delete |

Indexes: `(state)`, `(trial_ends_at)` where state = trial, `(plan_version_id)`.

**`SubscriptionState`**

```text
trial ──(first amount paid / super admin activates)──► active
trial ──(trial_ends_at passed)──────────────────────► expired
expired ──(first amount paid / super admin activates)► active
active ──(owner cancels)─────────────────────────────► cancelled
cancelled ──(owner resumes before period end)────────► active
cancelled ──(period end passed)──────────────────────► expired
active ──(renewal)───────────────────────────────────► active (new period)
active ◄──► grace ──► billing_suspended  (SPEC-112 only)
```

`readOnly()` = `[expired]` in this spec. `aiAllowed()` = not read-only. Every transition runs in
one transaction with `lockForUpdate()` on the row and writes one event (FR-030).

### `subscription_periods`

| Column | Type | Notes |
| --- | --- | --- |
| id | uuid | |
| subscription_id | uuid fk | |
| starts_at, ends_at | timestamp | unique `(subscription_id, starts_at)` (SC-006) |
| plan_version_id | uuid fk | |
| terms | jsonb | Copy used for this period |
| included_credits | int | What SPEC-111 grants for this period (FR-026) |
| order_id | uuid fk, null | The period's charge |
| timestamps | | Immutable |

## Orders

### `orders`

| Column | Type | Notes |
| --- | --- | --- |
| id | uuid | |
| hotel_group_id | uuid fk | Restrict on delete |
| subscription_id | uuid fk | |
| subscription_period_id | uuid fk, null | |
| kind | string | `OrderKind`: `first_period`, `period`, `upgrade`, `hotel_added`, `adjustment` |
| service_from, service_to | timestamp | Time the charge covers; used by margin (R12) |
| currency | char(3) | |
| net_minor | bigint | Sum of lines; negative only for `adjustment` |
| vat_rate | decimal(5,4) | Rate when created (FR-023a) |
| vat_minor | bigint | `round_half_up(net × rate)` |
| total_minor | bigint | net + vat |
| idempotency_key | string, unique | e.g. `period:{period_id}`, `hotel:{hotel_id}:{period_id}`, `upgrade:{subscription_id}:{at}` |
| voids_order_id | uuid fk, null | Adjustment that cancels another |
| reason | string, null | Required for `adjustment` |
| paid_at | timestamp, null | Set only by `SubscriptionPayments::confirmPaid()` |
| payment_reference | string, null | |
| created_by | uuid fk users, null | Null = system |
| timestamps | | Every other column immutable after insert (model refuses) |

### `order_lines`

| Column | Type | Notes |
| --- | --- | --- |
| id | uuid | |
| order_id | uuid fk | |
| hotel_id | uuid fk, null | Null-on-delete; the name is kept below |
| hotel_name | string | Snapshot |
| room_count | int | Snapshot (US5-2) |
| band_min_rooms, band_max_rooms | int, int null | Snapshot |
| fee_minor | bigint | Full-period fee for the band (for upgrades: the difference) |
| proration_numerator, proration_denominator | bigint | Seconds; 1/1 when not prorated |
| net_minor | bigint | `round_half_up(fee × num / den)` |

## Changes to existing tables

| Table | Change |
| --- | --- |
| `hotel_groups` | Drop `contract_value_monthly` (FR-029). Remove from `HotelGroup::$fillable`, `$casts`, superadmin account request and resource |
| `meter_events` / counters | New `MeterFeature::ROOMS` seat; no schema change |

## Events dispatched (consumed by SPEC-111)

| Event | Payload |
| --- | --- |
| `TrialStarted` | subscription, credits = `trial_credit_allowance`, valid until `trial_ends_at` |
| `SubscriptionPeriodStarted` | subscription, period (credits = `period.included_credits`, valid until `period.ends_at`), `activation` true for the first period |
| `SubscriptionUpgraded` | subscription, order, credits = difference, valid 12 months from `at` |
| `SubscriptionExpired` | subscription |

## Config (`config/billing.php`)

`trial_days` (14), `trial_credit_allowance` (int), `trial_hotel_limit` (1),
`trial_reminder_days` ([3, 1]), `vat_rate` ("0.1400"), `upgrade_credit_validity_months` (12).
