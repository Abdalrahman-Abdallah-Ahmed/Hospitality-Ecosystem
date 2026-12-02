# Research: Plans, Subscriptions & Trial

Decisions for [plan.md](plan.md). Each one starts from the code as it is on `main`
(2026-12-01).

## R1. Where a subscription starts

**Decision**: A `HotelGroup::created` hook starts the trial through
`App\Services\Billing\Subscriptions::startTrial()`. Registration needs no change of its own.

**Rationale**: Every account is born in one of three places: `Hotel::creating` →
`HotelGroup::singlePropertyFor()` (registration, benchmark seeding), and
`AccountAdministration::create()` (super admin). A hook on the account covers all three, the
same way `Hotel::creating` guarantees every hotel has an account. `DatabaseSeeder` runs
`WithoutModelEvents`, so seeders call `startTrial()` themselves, as they already do for
`HotelOperationalDefaults::ensure()`. A `subscriptions.hotel_group_id` unique index is the
real guarantee (FR-009); the hook is the convenience.

**Alternatives considered**: starting the trial in `RegisterUserController` and
`AccountAdministration` separately (misses `singlePropertyFor` callers); creating the
subscription lazily on first read (every reader would then have to handle "none").

## R2. Read-only for an expired account

**Decision**: A new middleware, `EnsureSubscriptionActive` (alias `subscription_active`), joins
the tenant group in `routes/api.php` after `not_suspended`. It lets `GET`/`HEAD` through, and
refuses any other method for an account whose subscription state is in
`SubscriptionState::readOnly()` (`expired`; `billing_suspended` is added there by SPEC-112).
The refusal is `402` with `body.reason = "subscription_inactive"` and `body.state`. Routes that
must keep working opt out with `->withoutMiddleware('subscription_active')`: logout, the owner's
billing routes, and voucher generation (renders a PDF of saved data).
`SubscriptionRouteInventoryTest` lists every opt-out by name and fails on a new one, the same
pattern as `SuspensionRouteInventoryTest`.

**Rationale**: One point, before route-model binding (registered in the priority list next to
`EnsureNotSuspended`), so an expired account learns nothing about whether an id exists and a
new route is covered by construction. `402 Payment Required` separates "pay to continue" from a
permission `403` and the suspension `403` (spec US3-2).

**Alternatives considered**: checks in each controller or policy (easy to miss one); a `403`
with a reason (clients already treat `403` as "not allowed", which hides the fix).

## R3. No AI for an expired account

**Decision**: `AiCostContext::for()` — the one point every AI call passes through — checks the
subscription before the spend ceiling, for the outermost context only. A new abstract
`App\Exceptions\AiRefusedException` becomes the parent of the existing
`AiSpendCeilingExceededException` and of a new `SubscriptionInactiveException`. The subscription
check sits before the existing ceiling `try` block, so `AiRun::refused()` is recorded once, with
reason `subscription_inactive`.

All eight places that open an AI context handle the parent:

| Call site | Today | Change |
| --- | --- | --- |
| `AiAdvisorController`, `ProcessInboundWhatsAppMessageJob` | catch the ceiling exception, answer with the unavailable reply | catch the parent |
| `ExtractGuestMemoriesJob`, `IndexKnowledgeDocumentJob` (2 places) | catch the ceiling exception, end the attempt | catch the parent |
| `CreateAiInsightsJob`, `GenerateActivityRecommendationsJob`, `SyncKnowledgeChunksJob` | catch nothing: a refusal fails the job, retries it and reports it | catch the parent, log one line with `$e->reason()`, end without retry |

Proactive messages are sent without AI (`SendProactiveMessageJob`), so this check does not stop
them. `EvaluateProactiveTriggersJob` skips hotels whose account is read-only instead (FR-015).

**Rationale**: The guest then gets `UNAVAILABLE_REPLY` through the path that already exists for
the ceiling, the inbound message is stored, and no provider call is made (FR-015). SPEC-111
will add a third child (credits exhausted) to the same parent, so its 0-credit rule lands on
the same eight sites with no further change there.

**Alternatives considered**: gating in each job (six jobs, plus every future one); reusing the
ceiling exception (the audit reason would say "spend ceiling" when it was not).

## R4. When a plan becomes active

**Decision**: Choosing a plan from `trial` or `expired` writes a *pending choice* on the
subscription (`pending_plan_version_id`, `pending_terms`) and one `first_period` order.
`App\Services\Billing\SubscriptionPayments::confirmPaid(Order $amount, string $reference, ?User $by)`
sets `paid_at`, and for a `first_period` amount activates the subscription in the same
transaction. It is idempotent, because a gateway resends webhooks (Principle VII): the same
amount with the same reference returns the existing result with no second write; a different
reference on a paid amount, or any payment on a voided amount, is refused with `409`. In this spec its only caller is the super-admin "mark paid" endpoint; SPEC-112's
gateway webhook will call the same method.

**Rationale**: Clarified 2026-11-28: activation waits for the first payment. Putting the
activation behind one method is what makes the gateway pluggable later (D26): the gateway only
has to call `confirmPaid()`. A super admin can also activate without payment (US2-1d), recorded
as `activated_without_payment`.

**Alternatives considered**: a separate `pending` subscription state (the account is still on
its trial, or still expired, in every respect, so a new state would have to behave like two
existing ones).

## R5. Money

**Decision**: Integer minor units (`bigint`, piastres for EGP) for every amount: `*_minor`
columns. VAT rate as `decimal(5,4)`. Arithmetic in PHP integers; proration and VAT use
`Brick\Math\BigRational` / `BigDecimal` (already installed through `brick/math`) with
`RoundingMode::HALF_UP`, once per line, then summed. Proration fraction is
`remaining seconds / period seconds`, stored on the line as its numerator and denominator.

**Rationale**: SC-004 needs amounts that recompute exactly by hand. Floats and `decimal:2` casts
(strings in PHP) both invite drift once fractions are involved. Storing the fraction keeps the
line explainable.

**Alternatives considered**: `decimal(12,2)` like `transactions` (fine for entered prices,
weak for proration); a money package (nothing else here needs one).

## R6. Billing periods

**Decision**: A subscription stores `period_anchor_at` (the moment of activation). Period *n*
runs from `anchor + n months` to `anchor + (n+1) months`, each computed from the anchor with
`addMonthsNoOverflow()`, never from the previous end, so a 31 January anchor gives 28 February
then 31 March. Each period is a `subscription_periods` row, unique on
`(subscription_id, starts_at)`.

**Rationale**: FR-012 and the edge case on 29th–31st. The unique key makes renewal idempotent
(SC-006).

## R7. The lifecycle job

**Decision**: One scheduled job, `App\Jobs\Billing\AdvanceSubscriptionsJob`, every 15 minutes,
`withoutOverlapping()`, on the `default` lane. For each subscription due, in a transaction with
`lockForUpdate()` on the subscription row: send due trial reminders, expire trials and
cancelled subscriptions, renew active ones (applying a scheduled downgrade or a version
migration first), creating every missed period in order (catch-up). Listed in
`tests/Inventory/entry_points.php` as `scope: cross_hotel` with its reason, like
`RebuildUsageCountersJob`.

**Rationale**: Account-level work, so it does not run inside one hotel's tenant context; the
room counts it reads go through `Room::withoutGlobalScope('hotel')`, the way
`MeteringService::recountSeats()` already reads guests and stays. 15 minutes meets SC-003 ("one
scheduler cycle").

## R8. Upgrade or downgrade

**Decision**: `PlanChanges::compare()` computes the account's total platform fee for the current
period under each plan from the current hotels and room counts. Higher → upgrade now; equal or
lower → scheduled (spec assumption). An upgrade writes an `upgrade` order with one line per
hotel of `(new fee − old fee) × remaining fraction`, swaps the subscription's terms, and
dispatches `SubscriptionUpgraded` with the full credit difference and a 12-month expiry.

**Rationale**: Clarified: credits are a balance, added in full, valid 12 months.

## R9. Hand-off to the credit ledger (SPEC-111)

**Decision**: This spec dispatches events and stores the figures; it grants nothing.
`TrialStarted` (trial allowance, ends at trial end), `SubscriptionPeriodStarted` (included
credits, valid for the period), `SubscriptionUpgraded` (credit difference, valid 12 months). No
listener is registered in this spec. The figures are also on `subscription_periods` and on the
upgrade order, so SPEC-111 can backfill from them.

**Rationale**: Keeps the boundary in the spec's Scope table, and gives SPEC-111 a stable input.

## R10. The trial hotel limit

**Finding**: Owners cannot add hotels today: `routes/api.php` registers the hotel resource
without `store`, and the only creators are registration (one hotel) and
`HotelAdministration::create()` (super admin).

**Decision**: The limit is enforced in `HotelAdministration::create()` through
`TrialLimits::assertCanAddHotel()`. A super admin adding a hotel past the limit gets `422`
(`body.reason = "trial_hotel_limit"`) and raises the limit first through its own endpoint, which
records the change. When a tenant hotel-creation route is added later, it calls the same method.
US1-5/6 are tested through the super-admin route. A hotel added mid-period to an active account
is charged on the same two paths (super-admin creation, a hotel moved into the account). Other
`Hotel::create()` callers (the benchmark seeding command) are not charged, by design.

**Alternatives considered**: a `Hotel::creating` hook (hundreds of tests build several hotels in
one account with `Hotel::create()`; it would also block a super admin silently).

## R11. Room count as a seat

**Decision**: New `MeterFeature::ROOMS` (`rooms`, unit `rooms`, category `seat`), recounted in
`MeteringService::recountSeats()`, with `Room` `created`/`deleted`/`restored`/`updated`
(hotel moved) hooks like `User`'s. Billing does not read the counter: an order reads each
hotel's room count from `rooms` at the moment it is created, and stores it on the line.

**Rationale**: FR-028 asks for the seat; the counter is account-level, and billing needs it per
hotel and at one moment.

## R12. Margin without the hand-filled value

**Decision**: Drop `hotel_groups.contract_value_monthly` in a new migration. `AiCostController`
and `FlagAiCostOverrunsJob` read revenue through a new
`App\Services\Billing\SubscriptionRevenue::forRange($account, $from, $to)`: the net amount
(VAT excluded) of each non-void platform order whose service period overlaps the range,
apportioned by the overlapping fraction of time, converted to USD with the `exchange_rates` row
in effect at the period start. The basis label becomes `subscription orders, apportioned
by time`. No amount → null with a reason; no rate → null with reason `no exchange rate`. The
whole-calendar-month restriction goes, because revenue is now apportioned by time like cost.

**Rationale**: FR-029. `CostVisibilityTest` forbids cost under `app/Services/Reports/`; this
service holds revenue only, under `app/Services/Billing/`, and the controller combines them as
today.

## R13. Who may do what

**Decision**: `SubscriptionPolicy`: `view` = the owner of the account, or an admin of the account
who reaches every hotel in it (`accessibleHotelIds()` contains all of the account's hotel ids);
`change` = `isOwner()` of that account. An admin who reaches only some hotels is refused,
because orders list every hotel by name and room count (Principle III). Not in the `Permission` enum (CLAUDE.md
item 4: billing could let an employee raise their own access, and it is account-level). Every
changing route also carries `not_impersonating` (FR-018). Custom terms → `409`,
`body.reason = "custom_terms"` (FR-018a).

## R14. Messages and language

**Decision**: New messages go in `lang/en/billing.php`. No Arabic file in this spec, as in spec
024: nothing in `app/` sets a request locale yet. The trial reminder mail is English. The guest
reply reuses the existing `UNAVAILABLE_REPLY`.
