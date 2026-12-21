# AI Cost Attribution API Documentation

WP-10 of Phase 2 v2.0. The system now records **what serving each account
costs us**, so that the gap between what a customer pays and what they cost
can be computed for the first time.

WP-8 counts what the customer used. This counts what we paid a provider to
give it to them. They are not the same number, and the gap between them is the
business.

Like WP-8, this phase **observes**. The one exception is the hard daily
ceiling — see [The two limits](#the-two-limits), which explains why it is an
exception and what it is not.

## The rule, and its one exception

> Store facts. Never store prices.

`meter_events` obeys that absolutely: no price column, and a test asserts its
absence.

`ai_usage_logs.cost_usd` is the deliberate exception, and it is worth being
precise about why it is not a violation. That column holds **what we paid a
supplier**, on a date, at a rate that applied then — a historical fact about a
completed transaction. What the rule forbids is writing **what a customer
owes** onto a usage row, because a customer charge goes stale the moment our
pricing changes and cannot be recomputed once quantity is buried under a rate.
Supplier cost has no such problem: it never changes retroactively.

## Tables

| Table | Role |
|---|---|
| `ai_usage_logs` | Append-only. One row per provider call. The model throws on update and delete. |
| `orders` | What each account owes (spec 034). Margin reads its revenue from them; see [subscriptions](subscriptions-api-documentation.md). |
| `exchange_rates` | USD per unit of a plan currency, entered by a super admin. Used only for margin. |

### Token columns mean something specific

The row stores the token counts that were priced, as the pricing package
normalised them, so a row's tokens always match its cost whatever the
provider's own dialect:

- `input_tokens` **excludes** anything served from cache. Cached tokens are in
  `cached_tokens`, priced at the cached rate. For drivers whose prompt count
  already includes the cache (Mistral, Groq, OpenAI-compatible), the cached
  part is taken out before it is stored.
- Cache *writes* are counted in `input_tokens`, but priced at the model's own
  cache-write rate (`cache_write_input_tokens`), so Anthropic's 1.25× premium is
  billed.
- `output_tokens` includes reasoning. OpenAI and Anthropic count reasoning
  inside the completion count; the `laravel/ai` Gemini and xAI drivers report
  it separately, and it is added to output for those two.

## Capture is central

Cost is captured by listening to the AI package's own events, in
`App\Listeners\RecordAiUsage`, wired in `AppServiceProvider`:

| Event | What it records |
|---|---|
| `PromptingAgent` | Starts the latency clock, counts the attempt |
| `AgentPrompted` | A completed chat call (covers streaming — `AgentStreamed` extends it) |
| `AgentFailedOver` | A failed attempt that fell over to another provider |
| `GeneratingEmbeddings` / `EmbeddingsGenerated` | Embedding calls |
| `Reranked` | Reranking calls |

**Nothing was added to any agent.** That is the requirement, not a preference:
the fifth agent someone writes next year is costed the day it is written,
because it goes through the same package code these events come from. There is
nothing to remember, and so nothing to forget.

### What a call site must declare

The events carry the model, the tokens and the latency. They know nothing
about hotels — the package has no idea our accounts exist. That half comes
from `AiCostContext`, the same shape as `EventLogger::asAiAgent()`:

```php
AiCostContext::for(
    kind: AiTriggerKind::GUEST_MESSAGE,
    hotel: $hotel,
    trigger: $guest,
    callback: fn () => $agent->prompt($message),
);
```

Contexts nest, and the innermost wins. This matters more than it looks: a
knowledge-base search inside a guest conversation embeds a query, and because
that embedding happens inside the conversation's context it is attributed to
the guest rather than filed as an anonymous system cost.

A call made with no context is **still logged**, as `unattributed`. It is not
guessed into whichever kind looked likely — guessing would put an invented
fact in the table that exists to hold measured ones. In practice that count
should always be zero; a non-zero one means a new call site skipped the
context, and the endpoint reports it explicitly.

### Where context is declared today

| Call site | Trigger kind |
|---|---|
| `ProcessInboundWhatsAppMessageJob` (guest sender) | `guest_message` |
| `ProcessInboundWhatsAppMessageJob` (admin sender) | `staff_request` |
| `AiAdvisorController@chat` | `staff_request` |
| `GenerateActivityRecommendationsJob` | `staff_request` |
| `CreateAiInsightsJob` | `scheduled_job` |
| `SyncKnowledgeChunksJob` | `scheduled_job` |
| `IndexKnowledgeDocumentJob` (embedding and AI vision) | `scheduled_job` |

Knowledge indexing is attributed to the source's own hotel and its account:
the embeddings for a hotel's articles, policies and documents, and the AI
vision calls that read images and scanned PDF pages
(`DocumentVisionAgent`, `config('knowledge.vision.provider')`, Gemini by
default). Global knowledge (`hotel_id = null`) runs with no hotel and no
account, so it is logged as **platform cost** — still captured, never billed to
a hotel. A hotel admin sees the usage (`knowledge_pages_read`,
`embeddings_generated`) but never the provider cost. An account that has hit its
daily spend ceiling gets its document marked `usage_limit_reached` instead of
indexed, and can re-index it later.

### Capability: which AI feature a call is reported under

Every row also carries `capability` (SPEC-091). It is the `App\Enums\AiAgentName` of the **AI run** the call belonged to, stamped by `AiCostRecorder` from `AiRun::agent()`. A call made outside any run is stamped `unattributed`.

This is not the same as the `agent` column, which holds the class that made the call. Work nested inside a turn counts toward the turn: the turn classifier (`TurnSignalAgent`), a knowledge-search embedding and an inline pitch's `RecommendationAgent` call inside a Concierge reply are all `concierge`. That is what lets the report say which capability drives the bill.

| Capability | Label | Usage features it is counted by |
|---|---|---|
| `concierge` | Concierge | `ai_messages`, `recommendations_generated` (inline pitches) |
| `admin_advisor` | Admin AI | `ai_messages` |
| `recommendation` | Recommendations | `recommendations_generated` |
| `insights` | Insights | `ai_insights_generated` |
| `document_vision` | Document reading | `knowledge_pages_read`, `embeddings_generated` |
| `guest_memory` | Guest memories | `guest_memory_extractions` |
| `knowledge` | Knowledge indexing | `embeddings_generated` |

`turn_signal` remains a valid value but is never a run of its own, so no row carries it. The mapping lives in `tests/Feature/AiPlatform/AiCapabilityCoverageTest.php`, as an exhaustive `match` over `AiAgentName`; no runtime code reads it. The test fails when a capability has no mapping, when a capability's run records none of its features, or when running it leaves a row with an `unattributed` capability or trigger.

Rows written before the column existed were backfilled once by migration `2026_10_11_000002`: first from their run's entry in `ai_activities`, then from the agent class. Embedding and reranking calls made outside any run stay `unattributed`.

**`trigger_kind` is the field that earns its keep.** It separates cost we
control from cost guests drive. `GuestConciergeAgent` answers anyone who can
message the hotel's number, so anyone who can message the hotel's number can
cause spend — and only one side of that split is bounded by anything we
decide.

## Pricing

Cost is calculated by one package, **`jkudish/laravel-ai-pricing`**, called
from `AiCostRecorder::price()`. Nothing else in the system multiplies tokens by
a rate.

Rates live in **`config/ai-pricing.php`**, under `prices`, keyed
`<laravel/ai provider>:<model>` and stated in USD per million tokens:

```php
'gemini:gemini-2.5-flash' => [
    'input_tokens' => ['amount' => '0.30', 'per' => '1000000'],
    'output_tokens' => ['amount' => '2.50', 'per' => '1000000'],
    'cached_input_tokens' => ['amount' => '0.03', 'per' => '1000000'],
    'cache_write_input_tokens' => ['amount' => '0.0833333333333333', 'per' => '1000000'],
],
```

The rates were taken from OpenRouter's public model lists
(`/api/v1/models` and `/api/v1/embeddings/models`) on 2026-11-26. They cover
the Gemini and OpenAI models the deployment can call plus the current
Anthropic, xAI, DeepSeek and Mistral families. The config's header explains
how OpenRouter ids map onto provider names.

**Checking the rates.** `tests/Feature/AiPlatform/AiPricingConfigTest.php`
compares every configured rate with OpenRouter's live list, and fails when a
price has changed, a model is gone, or a unit OpenRouter bills has no rate. It
needs internet, so `phpunit.xml` leaves its `live-pricing` group out of the
normal run:

```bash
php artisan test --group=live-pricing
```

**Changing a rate** is a config edit. Cost is computed and stored on the
`ai_usage_logs` row when the call is made, so a change never rewrites what an
earlier call cost. There is no dated price history any more: the stored row is
the history.

**Rates that change on a known date.** A configured price has no end date.
Models whose introductory rates end are therefore not in `prices`; they are
priced under a billing basis from the package snapshot that carries dated rate
windows, mapped in `config/ai_cost.php` under `pricing_bases`. The call is
quoted at the time it was made, so a call after the change costs the new rate.

| Model | Priced as | Rates double from |
|---|---|---|
| `gemini:gemini-3.8-flash` | `gemini-3.8-flash-standard` | 2027-01-01 |
| `gemini:gemini-3.7-flash` (retired, routed to 3.8) | `gemini-3.8-flash-standard` | 2027-01-01 |
| `gemini:gemini-3.6-flash` | `gemini-3.6-flash-standard` | 2027-01-01 |
| `gemini:gemini-4-argon` | `gemini-4-argon-standard` | 2026-12-01 |

**No network while pricing.** `offline` is `true` (`AI_PRICING_OFFLINE`, read
as a boolean whether written `true`/`false` or `1`/`0`), so a guest's request
never waits on OpenRouter or Portkey. A model missing from the config falls
back to the package's bundled, reviewed snapshot, and failing that is
unpriced.

**Readiness.** The `ai.models` check in `php artisan ops:readiness` prices the models
that actually run (each agent's cheapest text model on `ai.default`, and the
default embedding model on `ai.default_for_embeddings`) through the recorder,
and fails naming any `provider:model` that would be logged as an estimate.

### Estimated and unpriced calls

The package returns a quote marked `complete`, `partial` or `unavailable`.
Anything short of `complete` is logged with `cost_is_estimated = true`:

- **No price** for the model: cost zero, and the model is named under
  `unpriced_models` so that a zero meaning "not priced" is never read as a
  zero meaning "free".
- **A unit with no rate**, for example cached input on a model configured
  without `cached_input_tokens`: the units that have rates are priced, and the
  row is flagged.
- **A pricing failure**: if the package throws (a rate config it rejects, a
  usage shape it does not accept), the row is still written at zero and
  flagged, and the error is reported. A call that happened is never lost from
  the report, the ceiling or the overrun alert.
- **A failover attempt**: the provider may have billed what it processed
  before failing, but reports nothing we can read. Zero, flagged, not quoted.
  It is not listed under `unpriced_models`, which covers successful calls only.

A **rerank** is the one call recorded at zero and *not* flagged: providers bill
it per search, not per token, and no event reports a search count. It is not
an unpriced model, so it is not listed as one.

## Endpoint

```
GET /api/superadmin/ai-cost?from=2026-08-01&to=2026-08-31
```

Behind `super_admin`, like `/api/superadmin/usage`: it reports across every account,
so there is no single model to authorise against.

Both parameters are optional and default to the current calendar month.

### Response

```json
{
  "message": "AI cost fetched successfully.",
  "code": 200,
  "body": {
    "from": "2026-08-01",
    "to": "2026-08-31",
    "currency": "USD",
    "accounts": [{
      "hotel_group_id": "9d1f…",
      "account": "Domina Group",
      "ai_cost_usd": 347.10,
      "calls": 9104,
      "cost_per_call_usd": 0.038126,
      "by_trigger": {
        "guest_message": 295.60,
        "staff_request": 41.53,
        "scheduled_job": 9.97,
        "unattributed": 0.0
      },
      "by_model": { "gpt-5.4": 315.34, "gemini-embedding-2": 31.76 },
      "by_hotel": { "9a2c…": 347.10 },
      "by_capability": {
        "concierge": { "label": "Concierge", "calls": 8710, "input_tokens": 41200000, "output_tokens": 2900000, "ai_cost_usd": 296.40, "cost_is_estimated": false },
        "knowledge": { "label": "Knowledge indexing", "calls": 312, "input_tokens": 1900000, "output_tokens": 0, "ai_cost_usd": 31.76, "cost_is_estimated": false }
      },
      "retry_cost_usd": 13.95,
      "failed_calls": 37,
      "revenue": { "amount_minor": 5210000, "currency": "EGP", "net_of_vat": true },
      "exchange_rate": { "usd_per_unit": "0.02000000", "effective_from": "2026-12-01" },
      "revenue_usd": 1042.00,
      "gross_margin": 694.90,
      "gross_margin_pct": 66.7,
      "margin_basis": "subscription orders, apportioned by time",
      "margin_unavailable_reason": null,
      "cost_basis": "measured",
      "estimated_rows_pct": 0.0
    }],
    "unattributed": { "calls": 0, "ai_cost_usd": 0, "note": "…" },
    "unpriced_models": [],
    "notes": "All amounts are USD …"
  }
}
```

### Three reporting rules, enforced rather than left to the reader

1. **Every figure carries its basis.** `cost_basis` (`measured` / `mixed` /
   `estimated` / `no data`) and `estimated_rows_pct` are always present. A
   margin without provenance is exactly the confident-but-unverifiable number
   this framework exists to prevent.
2. **Every cost is USD.** Providers bill in USD and cost is stored in USD as
   charged. `currency` states it on every response.
3. **Margin is null where it is unknown** — never zero, never a guess, and
   always with `margin_unavailable_reason` saying why:
   - no order covers the range (a trial, or an account that never paid), or
   - no exchange rate is recorded for the order currency.

### Margin

Revenue comes from the account's orders (spec 034): the net amount, VAT
excluded, of every `first_period`, `period`, `upgrade` and `hotel_added` order (the last only on orders made before spec 045)
whose service time overlaps the range, apportioned by the overlapping time. A
voided order counts for nothing. It is converted to USD with the exchange rate
in effect when each order's service began, and both are shown: `revenue` in
its own currency, `exchange_rate`, and `revenue_usd`. Any date range works.

A first-period order counts only once it is paid: an unpaid plan choice is not revenue. `revenue` is `null` (never zero) when there is no revenue or no exchange rate, and also when the orders in the range are in more than one currency; `revenue_usd` then still sums them, each converted with its own rate and its currency's minor units, and `exchange_rate` is `null`.

Since 2026-12-01 there is no hand-filled contract value.

`by_capability` uses the same keys and labels as the `ai.by_capability` block of the usage reports ([usage metering](usage-metering-api-documentation.md)), so what an account used and what it cost can be read side by side:

- Only capabilities with at least one call are listed.
- `input_tokens` includes cached input.
- The per-capability `ai_cost_usd` values add up to the account's `ai_cost_usd`.
- `cost_is_estimated` is `true` when any call in the group was priced as an estimate, for example a model with no price on file that day.

`retry_cost_usd` is the part of the bill that bought nothing: a call that
retried three times cost four calls, and all four are logged with an `attempt`
number.

## The two limits

They are different mechanisms with different purposes, and conflating them is
the mistake this section exists to prevent.

| | Margin alert | Daily ceiling |
|---|---|---|
| Config | `alert_margin_threshold` (0.50) | `daily_ceiling_usd` (50.00) |
| Runs | `FlagAiCostOverrunsJob`, daily 04:30 | `AiSpendCeiling`, on every AI call |
| Asks | Is this account still profitable? | Is something running away? |
| Acts | **Never.** Logs and returns the flagged accounts. | Yes — throws `AiSpendCeilingExceededException`. |

The alert never throttles, and must not be extended to. A thin margin is a
commercial conversation or a misconfiguration, and neither is a decision a
cron job should make about a paying customer's service. Accounts with no
order revenue this month, or no exchange rate, are skipped rather than
defaulted: alerting on a guessed denominator trains people to ignore the alert.

The ceiling *may* act, because its purpose is stopping runaway loops and
hostile traffic rather than managing margin. It is set well above any
plausible day of real use, so crossing it should mean something is broken, not
that business was good. It pairs with the per-guest limits in P1-002 A-3:
those bound one conversation, this bounds a whole account. It is checked once
per outermost context, so it never stops a conversation halfway through.

## Failure never propagates

Same rule as metering, for the same reason:

```php
$this->recorder->safely(fn ($recorder) => $recorder->record(...));
```

If cost logging throws, the AI response has already been produced and must
still reach the caller. **A lost cost row is a line in a report. A lost answer
is a customer.** A test asserts the advisor still replies with the cost
recorder failing outright.

## Verified by

`tests/Feature/AiPlatform/AiCostAttributionTest.php` covers every acceptance
criterion, including that a later price change does not rewrite logged cost, that
cached input and cache writes are priced separately from fresh input, that an undeclared call is
recorded as `unattributed` rather than guessed, that the logs are append-only,
and that the schema stores no second currency.

## Deferred, and what would change

| Item | Status |
|---|---|
| `contract_value_monthly` | **Done.** Removed 2026-12-01; margin reads orders (spec 034). |
| Real provider prices | **Done.** `config/ai-pricing.php`, from OpenRouter, checked by `--group=live-pricing`. |
| Rerank pricing | Billed per search, not per token, and no event reports a search count, so rerank calls are logged at zero (not flagged). Needs its own treatment if it becomes material. |
| Per-call ceiling behaviour on the guest path | The exception propagates and the job fails. If a stopped account should instead send the guest a fallback message, catch `AiSpendCeilingExceededException` in `ProcessInboundWhatsAppMessageJob`. |
