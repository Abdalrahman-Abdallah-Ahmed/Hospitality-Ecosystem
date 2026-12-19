# Research: Free Plan After the Trial

## R1. A new `free` state, not `active` with a flag

- **Decision**: Add `SubscriptionState::FREE`.
- **Rationale**: Free differs from `active` on every rule keyed on state: not paying (`isPaying()` false → no due orders, no grace), no order per period, `awaitsFirstPayment()` true (upgrading is a first payment, `choose()` + `activate()`), `hotelJoined()` charges nothing, `cancel()` does not apply. Using `active` would need a "free" check in each of those places. With a state, most fall out of the existing enum methods.
- **State rules**: `readOnly()` excludes it; `renewing()` includes it (monthly periods and top-ups, `TopupController` checks `renews()`); `isPaying()` excludes it; `awaitsFirstPayment()` includes it.
- **Alternatives**: `active` + `terms.free` flag (scattered checks, risk of a Free account entering grace); a separate free-subscription table (duplicates the lifecycle).

## R2. Where the move happens

- **Decision**: `Subscriptions::moveToFree(Subscription, string $cause)` called by `AdvanceSubscriptionsJob` instead of `expire()` for (a) trials past `trial_ends_at`, (b) cancelled subscriptions past their period end. It falls back to `expire()` when no free fallback plan is published, or (cause b) when the account is over the free plan's limits.
- **Causes**: `trial_ended`; `owner_downgrade` (cancelled with `scheduled_plan_version_id` pointing at a free-fallback version, see R4); `cancellation_ended` (any other cancellation).
- **Inside** (row lock): state `free`, `plan_version_id` = free plan's current version, `terms` = snapshot, `period_anchor_at` = now, cancel fields cleared, pending choice **kept** (edge case: an unpaid choice stays payable). Start a period with no order, dispatch `SubscriptionPeriodStarted(activation: true)` (grants the allowance; expires the trial grant as `trial_converted`, already the listener's rule), audit `billing.moved_to_free` with cause, notify the owner.
- **Alternatives**: a listener on `SubscriptionExpired` that re-activates (expired then free in one tick: a wrong intermediate state and a wrong notice).

## R3. No orders for Free

- **Decision**: `Subscriptions::startPeriod()` creates no order when the subscription is `free` (`order_id` null). Renewal of `free` goes through the same `renew()` loop.
- **Rationale**: SC-002. A 0 EGP order cannot be paid through the gateway and a period order would fall due.
- **Free follows its own plan's current version**: on a Free renewal, if the subscription's **own** plan (`planVersion->plan`) is still published and its `current_version_id` differs from `plan_version_id`, that version applies first (US5, no `migrateSubscribers` needed). Never the fallback mark: marking another plan as fallback, unmarking or retiring one leaves existing Free accounts on the plan they have (spec edge case).
- **Monthly statement**: Free renewals keep `StaffNotices::periodClosed()`. The statement shows credits used, which supports the upgrade; it has no payments section to show.

## R4. Leaving Free

- **Upgrade**: unchanged first-payment path (`choose()` → first order → `confirmPaid()` → `activate()`). In `activate()`, when the subscription was `free`, the open Free period's grant (`period:{id}`) is expired through `CreditLedger::expire(..., 'plan_started')` (FR-016).
- **Downgrade to Free from paid**: choosing the free plan from `active` = `cancel()` (cancel at period end), then setting `scheduled_plan_version_id` to the free version in the same lock so the intent is recorded (`cancel()` clears it; `resume()` must clear it again). At period end R2 moves it to Free with cause `owner_downgrade`. Refused with `plan_limit` if the account is over Free's limits (FR-015a). In grace: refused by `cancel()` already (`overdue_orders`).
- **Choosing Free during the trial**: refused (`free_starts_after_trial`): Free starts by itself.
- **Alternatives**: `PlanChanges::schedule()` with a free version (would need renew() to switch state mid-loop; cancel already does the right thing).

## R5. AI features per plan

- **Decision**: `AiFeature` enum: `concierge`, `admin_advisor`, `insights`, `recommendations`, `proactive`. `AiFeature::forAgent(AiAgentName)`: CONCIERGE, TURN_SIGNAL, GUEST_MEMORY, KNOWLEDGE, DOCUMENT_VISION → concierge; ADMIN_ADVISOR → admin_advisor; INSIGHTS → insights; RECOMMENDATION → recommendations; UNATTRIBUTED → null (not gated).
- **Check**: in `AiCostContext::for()`, outermost context only, right after the read-only check, reading the same subscription row (`state`, `terms`). Trial and terms without `ai_features` allow everything. Throws `FeatureNotInPlanException` (`reason()` = `not_in_plan`), recorded on the AI run. Every caller already catches `AiRefusedException`.
- **Nested runs** (pitch generation inside a concierge turn) are not rechecked there, so pitching gets `PitchGate::NOT_IN_PLAN` in `evaluateCheapGates()`. Proactive: `EvaluateProactiveTriggersJob` filters hotels whose account plan lacks `proactive` (as it filters read-only today).
- **Endpoints**: advisor catches `FeatureNotInPlanException` → `402 {reason: not_in_plan, feature}`. Insights `store` and recommendation generation check up front and answer the same instead of queueing a job that will be refused. WhatsApp admin-advisor turns get a fixed "not in your plan" reply.
- **Alternatives**: gating by `MeterFeature` (too late, after the model call); hotel settings toggles (owner could switch them back on).

## R6. Limits

- **Decision**: `PlanLimits` replaces `TrialLimits`: `assertCanAddHotel(HotelGroup)` and `assertCanAddRooms(Hotel, int $count)`, both under the account row lock. Limits: trial → `trial_hotel_limit` / `trial_room_limit`; `free`/paid → `terms.max_hotels` / `terms.max_rooms` (null = none); other states → none (writes already blocked). Room count = the account's non-deleted rooms across hotels.
- **Callers**: `HotelAdministration` (hotels), `RoomController::store`, `CreateRoomTool`, `HotelSetupService::apply` (whole batch checked before insert), `ReservationImportWriter` (a row needing a new room past the limit fails with a row error; existing rooms keep importing).
- **Errors**: `BillingRuleException` 422, reason `plan_limit`, body `{limit: hotels|rooms, max, current}`. Trial hotel refusals keep `trial_hotel_limit` (no break for the frontend).
- **Trial limits**: `startTrial()` copies the free fallback's `max_hotels`/`max_rooms` into `trial_hotel_limit`/`trial_room_limit`; with none published, config `billing.trial_hotel_limit` and no room limit. A super admin can still raise either for one account.

## R7. Free fallback plan

- **Decision**: `plans.is_free_fallback` boolean, partial unique index (true, not deleted). Set through the super admin plan update; refused unless every band fee of the current version is 0. Free appears in `GET /plans` with `is_free: true`.
- **Paid defaults**: migration default `ai_features` = all five, limits null, so seeded and existing plans are unchanged (FR-004).

## R8. Notices

- **Decision**: `BillingNoticeKind::MOVED_TO_FREE` under the existing `billing.standing` notification kind (owner + admins, mail mandatory per that kind). Trial-ending text names Free and what is lost when a free fallback is published. When a trial moves to Free, `moved_to_free` replaces the "trial ended" reminder (one notice, not two); the "ended" reminder stays for a trial that becomes read-only.
- **Upgrades from Free** are counted from `billing.activated` events with `from: free` (SC-006). `lang/en`, `lang/ar`.
