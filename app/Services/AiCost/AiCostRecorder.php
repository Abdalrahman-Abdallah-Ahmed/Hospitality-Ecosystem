<?php

namespace App\Services\AiCost;

use App\Enums\AiAgentName;
use App\Enums\AiOperation;
use App\Models\AiUsageLog;
use App\Support\Ai\AiCostContext;
use App\Support\Ai\AiRun;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Jkudish\LaravelAiPricing\Adapters\LaravelAiObservationAdapter;
use Jkudish\LaravelAiPricing\Enums\CostCompleteness;
use Jkudish\LaravelAiPricing\Facades\AiPricing;

/**
 * The one writer for AI cost. Turns a provider call into a priced,
 * append-only row.
 *
 * Callers must never let a failure here reach the user — see safely(). The
 * same rule metering follows: losing a cost row costs us a line in a report,
 * losing the AI response costs a guest their answer.
 */
class AiCostRecorder
{
    /**
     * Run a cost-logging call so that it cannot break what it is measuring.
     *
     * Every listener goes through this. If cost logging throws — a database
     * blip — the AI response has already been produced and must still reach
     * the caller.
     */
    public function safely(callable $callback): void
    {
        try {
            $callback($this);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Record one provider call. Token counts are laravel/ai's, as its events
     * report them: inputTokens excludes cache reads and writes, outputTokens
     * is its completion count. The row stores the counts that were priced
     * (see price()), so its tokens always match its cost.
     */
    public function record(
        string $agent,
        string $provider,
        string $model,
        AiOperation $operation,
        int $inputTokens = 0,
        int $outputTokens = 0,
        int $cachedTokens = 0,
        int $cacheWriteTokens = 0,
        int $reasoningTokens = 0,
        int $toolCalls = 0,
        ?int $latencyMs = null,
        bool $succeeded = true,
        ?string $failureReason = null,
        ?int $attempt = null,
        ?Carbon $occurredAt = null,
    ): AiUsageLog {
        $occurredAt ??= now();
        $context = AiCostContext::current();

        $priced = $this->price($provider, $model, $operation, $succeeded, [
            'promptTokens' => $inputTokens,
            'completionTokens' => $outputTokens,
            'cacheReadInputTokens' => $cachedTokens,
            'cacheWriteInputTokens' => $cacheWriteTokens,
            'reasoningTokens' => $reasoningTokens,
        ], $occurredAt);

        return AiUsageLog::create([
            'hotel_group_id' => $context['account']?->getKey(),
            'hotel_id' => $context['hotel']?->getKey(),
            'agent' => $agent,
            'provider' => $provider,
            'model' => $model,
            'operation' => $operation->value,
            'input_tokens' => $priced['input_tokens'],
            'output_tokens' => $priced['output_tokens'],
            'cached_tokens' => $priced['cached_tokens'],
            'tool_calls' => $toolCalls,
            'cost_usd' => $priced['cost'],
            'cost_is_estimated' => $priced['estimated'],
            'latency_ms' => $latencyMs,
            'succeeded' => $succeeded,
            'failure_reason' => $failureReason,
            'attempt' => $attempt ?? AiCostContext::currentAttempt(),
            'trigger_type' => $context['trigger']?->getMorphClass(),
            'trigger_id' => $context['trigger']?->getKey(),
            'trigger_kind' => $context['kind']->value,
            // The run this call belongs to, so the run's usage is summed from
            // what was measured (SPEC-083).
            'ai_run_id' => AiRun::id(),
            // The capability it is reported under: the run's agent, so work
            // nested in a turn (the classifier, a search embedding) counts
            // toward the turn. Outside any run it is unattributed, visibly.
            'capability' => (AiRun::agent() ?? AiAgentName::UNATTRIBUTED)->value,
            'occurred_at' => $occurredAt,
        ]);
    }

    /**
     * What this call cost, priced by jkudish/laravel-ai-pricing — the only
     * place AI cost is calculated — at the rate in effect when it was made.
     *
     * Returns the cost, whether it is estimated rather than measured, and the
     * token counts that were priced. The cost and the flag travel together
     * all the way to the endpoint: anything short of a complete quote is an
     * estimate.
     *
     * The counts are the package's normalized ones, whatever the driver's
     * dialect: input excludes cache reads and includes cache writes (the
     * model read them too), and output includes reasoning tokens a driver
     * reports outside its completion count (Gemini, xAI).
     *
     * Two kinds of call are not quoted:
     *  - A failed attempt that fell over to another provider. The provider may
     *    have billed for what it processed before failing, but reports nothing
     *    we can read, so the row is a known-incomplete zero: estimated.
     *  - A rerank. Providers bill it per search, not per token, and no event
     *    reports a search count. It is recorded at zero, exact, so a call that
     *    worked as configured is not listed as an unpriced model. It needs its
     *    own pricing if rerank spend ever becomes material.
     *
     * If the package cannot price a call at all (a rate config it rejects, a
     * usage shape it does not accept) the row is still written, at zero and
     * estimated. A pricing failure must never lose the record of a call that
     * happened: the report, the ceiling and the overrun alert all read it.
     *
     * @param  array{promptTokens: int, completionTokens: int, cacheReadInputTokens: int, cacheWriteInputTokens: int, reasoningTokens: int}  $usage
     * @return array{cost: float, estimated: bool, input_tokens: int, output_tokens: int, cached_tokens: int}
     */
    public function price(string $provider, string $model, AiOperation $operation, bool $succeeded, array $usage, CarbonInterface $on): array
    {
        $reported = [
            'input_tokens' => $usage['promptTokens'] + $usage['cacheWriteInputTokens'],
            'output_tokens' => $usage['completionTokens'],
            'cached_tokens' => $usage['cacheReadInputTokens'],
        ];

        if (! $succeeded) {
            return ['cost' => 0.0, 'estimated' => true, ...$reported];
        }

        if ($operation === AiOperation::RERANK) {
            return ['cost' => 0.0, 'estimated' => false, ...$reported];
        }

        try {
            $observation = app(LaravelAiObservationAdapter::class)->adapt([
                'provider' => $provider,
                'model' => $model,
                'usage' => $usage,
            ]);

            $quote = AiPricing::quote(
                $observation->identity->provider,
                $this->basis($provider, $model),
                $observation->usage,
                $on->toDateTimeImmutable(),
            );
        } catch (\Throwable $e) {
            report($e);

            Log::warning('AI call could not be priced; cost recorded as an estimate of zero.', [
                'provider' => $provider,
                'model' => $model,
                'error' => $e->getMessage(),
            ]);

            return ['cost' => 0.0, 'estimated' => true, ...$reported];
        }

        if ($quote->completeness !== CostCompleteness::Complete) {
            // An unpriced model is a gap, not a free call. The estimated flag
            // plus the endpoint's unpriced-model list make sure a zero is
            // never read as "this cost nothing".
            Log::warning('AI call could not be fully priced; cost recorded as an estimate.', [
                'provider' => $provider,
                'model' => $model,
                'completeness' => $quote->completeness->value,
                'missing_units' => $quote->missingUnits,
            ]);
        }

        $tokens = $observation->usage;
        $cacheWrites = $tokens->quantity('cache_write_input_tokens')
            ->plus($tokens->quantity('cache_write_input_tokens_5m'))
            ->plus($tokens->quantity('cache_write_input_tokens_1h'));

        return [
            'cost' => $quote->amount?->toScale(6, RoundingMode::HalfUp)->toFloat() ?? 0.0,
            'estimated' => $quote->completeness !== CostCompleteness::Complete,
            'input_tokens' => $tokens->quantity('input_tokens')->plus($cacheWrites)->toInt(),
            'output_tokens' => $tokens->quantity('output_tokens')->toInt(),
            'cached_tokens' => $tokens->quantity('cached_input_tokens')->toInt(),
        ];
    }

    /**
     * The identity a model is priced under: usually the model itself, but a
     * model whose rates change on a known date is priced under a billing
     * basis with dated rate windows (`ai_cost.pricing_bases`), so a call made
     * after the change is costed at the new rate rather than the old one.
     */
    private function basis(string $provider, string $model): string
    {
        return config('ai_cost.pricing_bases', [])["{$provider}:{$model}"] ?? $model;
    }
}
