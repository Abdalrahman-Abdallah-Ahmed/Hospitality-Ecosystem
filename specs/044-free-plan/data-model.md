# Data Model: Free Plan After the Trial

One migration: `2026_12_19_000001_add_free_plan_terms.php`. No new table.

## plans

| Column | Type | Notes |
| --- | --- | --- |
| `is_free_fallback` | boolean, default false | Partial unique index `plans_one_free_fallback` on `(is_free_fallback)` where true and `deleted_at` null. Only settable when every band fee of the current version is 0 |

## plan_versions

| Column | Type | Notes |
| --- | --- | --- |
| `ai_features` | jsonb, not null, default all five | List of `AiFeature` values. Validated: known values, no duplicates. Frozen with the version |
| `max_hotels` | unsigned int, nullable | null = no limit; ≥ 1 |
| `max_rooms` | unsigned int, nullable | null = no limit; ≥ 1 |

`PlanCatalogue::VERSION_FIELDS` and `snapshot()` add the three; `snapshot()` also adds `free: bool` (plan's mark). Custom terms keep them from the version.

## subscriptions

| Column | Type | Notes |
| --- | --- | --- |
| `trial_room_limit` | unsigned int, nullable | Copied at trial start from the free fallback's `max_rooms`; null = none. Super admin can change it like `trial_hotel_limit` |
| `state` | existing string | New value `free` |

`terms` (jsonb snapshot) gains `ai_features`, `max_hotels`, `max_rooms`, `free`. Subscriptions without these keys (none in production) read as all features, no limits.

## subscription_periods

Free periods: `order_id` null, `included_credits` = Free's monthly credits.

## Enums

- `SubscriptionState::FREE = 'free'` — `readOnly()` no; `renewing()` yes; `isPaying()` no; `awaitsFirstPayment()` yes.
- `AiFeature` (new): `concierge`, `admin_advisor`, `insights`, `recommendations`, `proactive`; `forAgent(AiAgentName): ?self`.
- `BillingNoticeKind::MOVED_TO_FREE = 'moved_to_free'`.
- `PitchGate::NOT_IN_PLAN = 'not_in_plan'`.

## State transitions

```text
trial ──(trial end, free fallback published)──────────────▶ free
trial ──(trial end, none published)───────────────────────▶ expired
trial ──(first order paid)────────────────────────────────▶ active
active ──(cancel)─────────────────────────────────────────▶ cancelled
cancelled ──(period end, within Free's limits, fallback)──▶ free
cancelled ──(period end, over limits or no fallback)──────▶ expired
free ──(month ends)───────────────────────────────────────▶ free (new period, credits, no order)
free ──(first order paid)─────────────────────────────────▶ active (Free grant expires)
active/grace/suspended ─ unchanged (spec 036)
```

## Platform events

`billing.moved_to_free` (context: `cause` = `trial_ended` | `owner_downgrade` | `cancellation_ended`, `plan_version_id`), `billing.plan_free_fallback_set`, existing `billing.activated` when leaving Free (context gains `from: free`).
