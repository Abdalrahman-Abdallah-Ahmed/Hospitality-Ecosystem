<?php

namespace App\Services\AiCost;

use App\Models\AiUsageLog;

/**
 * The AI usage an evaluation turn caused (spec 040, research R7), read from
 * the rows RecordAiUsage wrote for it, so eval figures are priced exactly as
 * production spend is. Read only.
 *
 * It lives here because CostVisibilityTest allows cost data under
 * app/Services/AiCost/ only: the eval harness gets numbers from this class
 * and never touches the usage table itself.
 *
 * The marker is the list of row ids that already exist, not a highest id or a
 * timestamp: the keys are UUIDs, and the eval clock is frozen, so every row of
 * a case has the same created_at. Inside a case's transaction the table holds
 * only that case's rows, so the list stays short.
 */
class EvalUsageMeter
{
    /** The cost of every usage row the app tried to write since counting started. */
    private float $attemptedUsd = 0.0;

    private bool $counting = false;

    /**
     * Count each usage row as it is created, before the insert. A row whose
     * insert fails (a transaction a failed query aborted) is still counted:
     * the model call it records was paid for.
     */
    public function startCounting(): void
    {
        if (! $this->counting) {
            AiUsageLog::creating(function (AiUsageLog $row) {
                $this->attemptedUsd += (float) $row->cost_usd;
            });
            $this->counting = true;
        }
    }

    public function attemptedUsd(): float
    {
        return $this->attemptedUsd;
    }

    /**
     * @return list<string>
     */
    public function mark(): array
    {
        return AiUsageLog::query()->pluck('id')->all();
    }

    /**
     * The rows written since the marker, summed per agent (GuestConciergeAgent,
     * TurnSignalAgent, Embeddings, RubricJudge…).
     *
     * @param  list<string>  $marker
     * @return array<string, array{calls: int, input_tokens: int, output_tokens: int, cached_tokens: int, latency_ms: int, cost_usd: float}>
     */
    public function since(array $marker): array
    {
        return AiUsageLog::query()
            ->whereNotIn('id', $marker)
            ->get(['agent', 'input_tokens', 'output_tokens', 'cached_tokens', 'latency_ms', 'cost_usd'])
            ->groupBy('agent')
            ->map(fn ($rows) => [
                'calls' => $rows->count(),
                'input_tokens' => (int) $rows->sum('input_tokens'),
                'output_tokens' => (int) $rows->sum('output_tokens'),
                'cached_tokens' => (int) $rows->sum('cached_tokens'),
                'latency_ms' => (int) $rows->sum('latency_ms'),
                'cost_usd' => round((float) $rows->sum('cost_usd'), 6),
            ])
            ->all();
    }
}
