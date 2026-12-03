# Research: AI Credit Ledger & Enforcement

**Spec**: [spec.md](spec.md) · **Date**: 2026-12-02

Every decision below was taken from the code as it stands on `main` (54fa96d). No open
unknowns remain.

## R1. Where a debit is recorded

**Decision**: Inside `MeteringService::record()`, in the same database transaction as the meter
event, through a savepoint: `CreditLedger::debitFor(MeterEvent $event)`. A debit carries
`meter_event_id` with a unique index.

**Rationale**:
- Every cost-driver meter call already goes through `record()`/`recordForHotel()` (advisor,
  guest reply, insights, recommendations ×2, memory extraction, embeddings ×2, pages read,
  proactive sends). One hook covers them all, and a new AI feature that meters is debited with
  no change at its call site.
- The meter event is already idempotent (`(hotel_group_id, idempotency_key)` unique, `23505`
  returns null). A replay creates no event and so no debit. A unique `meter_event_id` on the
  debit makes "exactly once" (FR-013) a database fact.
- The savepoint keeps metering's contract: if the debit throws, the error is reported and the
  meter event still commits. The event without a debit is what reconciliation reports (R9).
- Debits never come from `ai_usage_logs` or provider cost (spec assumption; D20).

**Alternatives considered**:
- *Listen to `AgentPrompted` / usage logs*: prices tokens, not actions; contradicts D20.
- *Debit after commit, outside the transaction*: a crash between the two loses debits silently
  in normal operation, not only on errors.
- *Debit at each call site*: 10 places today, and every future one must remember.

## R2. Which meter features cost credits

**Decision**: The rate key is the meter feature code for every cost driver
(`CreditRateSet::codes()` already lists them), plus `whatsapp_outbound` for
`PROACTIVE_MESSAGES_SENT` events only. Debit = `rate × quantity`. A rate of 0 records no
entry. Value signals and seats are never debited.

| Meter feature | Rate key | Agent / caller |
| --- | --- | --- |
| `ai_messages` | `ai_messages` | guest reply (concierge), admin advisor |
| `ai_insights_generated` | same | insights job |
| `recommendations_generated` | same | generation job, pitch generator |
| `guest_memory_extractions` | same | memory job |
| `embeddings_generated` | same (knowledge) | index job, sync job |
| `knowledge_pages_read` | same (knowledge) | index job (document vision) |
| `proactive_messages_sent` | `whatsapp_outbound` | proactive send job |

**Rationale**: Clarification 2026-12-02: only hotel-started messages take the WhatsApp rate.
Proactive messages are the only hotel-started sends today; templates will meter the same
feature or a new one mapped here. Guest replies send through the concierge path, which meters
`ai_messages` only.

**Note**: Guest replies and advisor turns share `ai_messages`, so they share one rate. The
catalogue cannot price them separately without a new meter feature; that is not needed for
D20's example rates and is left for later.

## R3. Which rates apply

**Decision**: `CreditRates::for(HotelGroup)` returns `subscription.terms.credit_rates` when the
subscription has terms. A trial has no terms (spec 034 `startTrial()`), so it uses the latest
published `CreditRateSet`. With neither, every rate is 0 and reconciliation lists the debits as
`unpriced` (spec edge case). The rates and the rate-set version used are copied onto each debit
entry.

**Rationale**: FR-012 / spec 034 FR-027. Copying the rate onto the entry makes the ledger
self-explaining and lets reconciliation recompute the expected debit.

## R4. Ledger shape: grants, entries and a balance row

**Decision**: Three tables (details in [data-model.md](data-model.md)):
- `credit_grants`: one row per grant with its source, scope (`account` or `knowledge` for
  onboarding), credits, expiry and a cached `remaining`.
- `credit_entries`: the immutable ledger. Kinds `grant`, `debit`, `expiry`, `repayment`,
  `adjustment_grant`, `adjustment_debit`. A debit that spans several grants is several entries
  sharing one `debit_id`; a debit beyond every grant is an entry with no grant (an overdraft).
- `credit_balances`: one row per account, the cached account balance and the lock target.

**Balance rules** (FR-003, FR-014a):
- Account balance = Σ credits of account-scope grant/adjustment-grant entries − Σ debit,
  expiry and adjustment-debit entries outside the knowledge scope. Repayments don't change it.
- A grant's remaining = its credits − Σ debit, expiry and repayment entries drawn from it.
- Overdraft outstanding = Σ unrepaid overdraft entries. A new account-scope grant first writes
  a `repayment` entry against itself for that amount (clarification Q1, 2026-12-02).
- The rebuild (`CreditLedger::rebuild()`) recomputes every grant's remaining and every balance
  from `credit_entries` alone; a test and the super-admin reconciliation compare it to the cache.

**Rationale**: The cached `remaining` makes the 0-credit check one indexed read, not an
aggregate on every AI call. The entries stay the truth.

**Alternatives considered**: *A single entries table with a running balance column*: needs a
strict per-account sequence and doesn't answer "how much of this top-up is left" without a
replay. *Grants only with mutable remaining*: not auditable, breaks FR-002.

## R5. Spending order and concurrency

**Decision**: A debit locks the account's `credit_balances` row (`FOR UPDATE`), then draws in
this order: for knowledge features only, the hotel's unexpired onboarding grant; then the
current plan or trial grant; then the other unexpired account grants by `expires_at` ascending
(ties by `created_at`); anything left is an overdraft. Grants whose `expires_at` is at or before
the event's `occurred_at` are never drawn, so a late expiry job doesn't change the result
(spec edge case).

**Rationale**: The lock serialises the few debits per account per second; two actions finishing
together both debit in full (spec edge case), and neither can double-spend a grant.

## R6. The 0-credit refusal

**Decision**: A third `AiRefusedException` child, `CreditsExhaustedException`
(`reason() = 'credits_exhausted'`), thrown by `AiCostContext::for()` for the **outermost**
context only, after the read-only check and before the spend ceiling, when:
- the account's available balance (Σ unexpired account-grant remaining − overdraft) is ≤ 0, and
- the run is not knowledge work (`DOCUMENT_VISION`, `KNOWLEDGE`) with the hotel's onboarding
  grant still holding credits.

The refusal is recorded through `AiRun::refused(...)` as the other two are.

**Rationale**: FR-018. Every caller already catches the parent: the advisor controller, the
insights, recommendation and memory jobs (`EndWhenAiRefused`, no retry, FR-022), the knowledge
jobs (which map it to a document failure, R8), and the WhatsApp job (R7). Nested contexts are
not rechecked, so a guest reply's embedded search never stops halfway (FR-021).

**Advisor response**: `AiAdvisorController` answers every refusal with `503` "temporarily
unavailable" today. It gains a branch for `CreditsExhaustedException`: `402` with
`body.reason = credits_exhausted` and a message that names credits and the top-up path
(FR-023), matching the `402` spec 034 uses for a read-only account's writes. Both share the status code, so clients branch on `body.reason`; this goes in `docs/latest-changes-2026-12-02.md`. The other two
refusals keep `503`, because the spend ceiling must not reveal cost.

**Proactive messages** don't open an AI context: their text is written when the recommendation
is generated. `SendProactiveMessageJob` checks `CreditBalances::available()` at start and skips
with a new `ProactiveSkipReason::CREDITS_EXHAUSTED`, so no hotel-started message goes out at 0.

**Alternatives considered**: *A middleware on AI routes*: misses jobs and the WhatsApp path.
*A `Permission`*: rejected by FR-018; credits are not a role grant.

## R7. Guest replies at 0 credits

**Decision**: `ProcessInboundWhatsAppMessageJob` catches `CreditsExhaustedException` before the
generic `AiRefusedException`:
1. the inbound message is already stored (unchanged);
2. `GuestRequestService::escalate()` is called with reason `credits_exhausted`. It already
   keeps one open escalation per guest and appends later messages;
3. the fixed reply `billing.credits_exhausted_guest_reply` is sent at most once per guest per
   24 hours, with the same cache-key pattern as the suspended-hotel reply
   (`SUSPENDED_REPLY_SECONDS`), keyed `credits-reply:{hotel}:{phone}`;
4. no meter event, so no debit (FR-019).

The reply is in `lang/en/billing.php` and `lang/ar/billing.php`, chosen from
`guest.preferred_language` when known, otherwise English (constitution: guest-facing text
SHOULD follow the guest's language).

**Unknown sender** (no guest record): no escalation is possible; the fixed reply is still
limited to once per 24 hours per phone.

## R8. Knowledge indexing at 0

**Decision**: New `KnowledgeDocumentFailure::CREDITS_EXHAUSTED`. `IndexKnowledgeDocumentJob`
and `SyncKnowledgeChunksJob` map `CreditsExhaustedException` to it, like the existing
`SUBSCRIPTION_INACTIVE` / `USAGE_LIMIT_REACHED` mapping, not retryable. The existing
`POST /knowledge-documents/{id}/reindex` is how an admin retries (spec assumption).

## R9. Reconciliation

**Decision**: `CreditReconciliation::for(HotelGroup, from, to)`, computed on request, never
stored. Per cost-driver feature it returns: metered quantity, expected credits (Σ quantity ×
the rate copied on the debit, or the account's rates for events with no debit), debited
credits, AI usage log count for the matching agents, and a mismatch list:
- `meter_without_debit`: cost-driver event with a non-zero rate and no debit;
- `debit_without_meter`: impossible by foreign key, checked anyway;
- `amount_mismatch`: debit ≠ rate × quantity;
- `unpriced`: no rates found (R3);
- `usage_without_meter`: AI runs that succeeded with usage logs but no meter event in the same
  run, for the agents that meter per run (advisor, concierge, insights, memory); others are
  shown as counts only, because they meter per document or chunk.

It also includes the cached-vs-rebuilt balance comparison (R4). Super-admin only.

## R10. Notices at 80 % and 100 %

**Decision**: After each debit, `CreditAlerts::check($account)` (in the debit transaction,
cheap). The period is the current subscription period, or the trial window.
- *available in period* = balance at period start (snapshotted on `credit_balances` when the
  plan or trial grant is recorded) + account grants recorded since.
- *used in period* = Σ debits since period start.
- 80 %: used ≥ 0.8 × available, checked only when available > 0 (a period with nothing available
  goes straight to the 100 % notice). 100 %: balance ≤ 0.
- Checked after every debit, grant, expiry and adjustment, since an expiry can also reach 0.

`credit_alerts` rows are unique per `(account, period_key, threshold, arm)`. A grant that lifts
the balance back above a threshold bumps `arm` on `credit_balances`, re-arming it (FR-024). A
new period has a new `period_key`. The notification is sent after commit through
`CreditThresholdNotification` (queued, `realtime` lane is not needed; `default`), with the
`mail` and `database` channels, to the owner and every admin of the account's hotels.

**Rationale**: unique rows make "once per threshold" a database fact even when two debits
cross it together.

## R11. In-app notifications

**Decision**: Laravel's database notification channel: the standard `notifications` table
(UUID `notifiable` morph, `data` JSON, `read_at`). Three routes for the signed-in user:
`GET /notifications`, `POST /notifications/{id}/read`, `POST /notifications/read-all`. They
read `$request->user()->notifications()`, so a user only ever sees their own (FR-024a).

- They work in any hotel the user is in and need no hotel choice (`withoutMiddleware('hotel_choice')`,
  like `/check-paired`).
- Mark-as-read keeps working for a read-only account: opted out of `subscription_active` and
  listed in `SubscriptionRouteInventoryTest`.
- During impersonation, listing works and marking read is refused (`not_impersonating`), so a
  support session never clears the user's unread state.
- A failed mail never blocks the database row: the two channels are delivered independently by
  Laravel, and the notification is dispatched after the debit's commit (FR-024b).

**Alternatives considered**: *A custom notifications table*: the framework table does exactly
this; constitution II (reuse).

## R12. Top-ups

**Decision**:
- `OrderKind::TOPUP`. `Orders::forTopup(Subscription, TopupPack, User)` builds an order with no
  lines; `net_minor` is the pack price, VAT as usual, currency the pack's. A new migration adds
  `orders.topup_pack_id` (nullable FK) and `orders.topup_credits` (snapshot of the pack's
  credits and `validity_months` in `topup_terms` JSON), so a later pack edit changes nothing.
- `POST /subscription/topups` (owner only, `not_impersonating`, subscription must be `active`,
  pack `published`). Refused `409 subscription_not_active` with a "choose a plan" message for a
  trial or read-only account (clarification Q4).
- `SubscriptionPayments::confirmPaid()` gains one branch: a paid `TOPUP` order calls
  `CreditLedger::grantTopup($order)` inside the same transaction; the grant's idempotency key is
  `topup:{order_id}` (FR-026). Voided orders are already refused there.

## R13. Grants from spec 034 events

**Decision**: One listener class, `GrantCreditsFromBilling`, with three handlers, run
synchronously inside the dispatching transaction (the events are dispatched inside
`Subscriptions::locked()`):

| Event | Grant | Expires | Idempotency key |
| --- | --- | --- | --- |
| `TrialStarted` | `trial`, `trial_credit_allowance` | `trial_ends_at` | `trial:{subscription}` |
| `SubscriptionPeriodStarted` | `plan_period`, `period.included_credits` | `period.ends_at` | `period:{period}` |
| `SubscriptionUpgraded` | `upgrade`, `$credits` | `$creditsExpireAt` | `upgrade:{order}` |

On `SubscriptionPeriodStarted` with `activation: true`, the unexpired trial grant is expired at
`period.starts_at` (clarification: trial credits expire at activation). On renewal the previous
plan grant has `expires_at = ends_at` of its period and needs no action.

`TrialStarted` fires from `HotelGroup::created`, so the grant exists before the first hotel.
A zero-credit grant (an account with 0 included credits) is recorded with 0 for traceability.

## R14. Onboarding allowance

**Decision**: `Hotel::created` calls `CreditLedger::grantOnboarding($hotel)`: scope `knowledge`,
`hotel_id` set, `config('billing.onboarding_credit_allowance')` (default 500), expiring 12 months
after creation (clarification Q2), key `onboarding:{hotel}`. `Hotel::deleted` and a change of
`hotel_group_id` expire its remaining onboarding credits (spec edge case). `DatabaseSeeder` runs
without model events, so it calls the same method for seeded hotels.

## R15. Expiry

**Decision**: `ExpireCreditGrantsJob`, every 15 minutes on the `default` lane, cross-hotel with a
reason (it is account-level). For each grant with `expires_at <= now`, `remaining > 0` and no
`expired_at`, it writes one `expiry` entry for exactly `remaining` and stamps `expired_at`, under
the account lock. Idempotent: the stamp and a unique `(grant_id)` partial index on expiry entries.

## R16. Visibility and the admin's hotel reach

**Decision**: Account-level routes in `routes/api.php` beside `/subscription`, admin-only through
`CreditPolicy` (no `Permission` case, like billing and usage):
`GET /credits` (balance), `GET /credits/entries` (history, `GenericIndexRequest`),
`GET /credits/usage?period=`. Per-hotel figures are filtered to
`$user->accessibleHotelIds()`; account grants and the total are shown to every admin
(clarification Q3). The owner reaches every hotel of the account. Resources never carry
cost, USD or exchange-rate fields (SC-006 test scans the JSON).

Super admin: `GET /api/superadmin/accounts/{account}/credits`, `/credits/entries`,
`POST /credits/adjustments`, `GET /credits/reconciliation`, and `GET /credits/accounts` (list by
balance, `?below_percent=20`, `?at_or_below_zero=1`).

## R17. Manual adjustments

**Decision**: `CreditLedger::adjust(HotelGroup, int $credits, string $reason, User $by, ?Carbon $expiresAt)`.
Positive: an `adjustment` grant (default expiry 12 months). Negative: an `adjustment_debit`
drawn like a debit (R5) and refused with `422` if it would take the balance below 0 (FR-010).
Each writes `EventLogger::recordPlatform('billing.credits_adjusted', …)`. Super-admin route
only, so an impersonation session (a hotel token) can never reach it (FR-033).
