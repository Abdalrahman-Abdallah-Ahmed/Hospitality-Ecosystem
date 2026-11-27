<?php

namespace App\Services\AiCost;

use App\Enums\AiOperation;
use Laravel\Ai\Ai;

/**
 * Whether cost can be attributed for the AI models in use: a model the
 * recorder cannot fully price is logged as an estimate.
 *
 * It asks the recorder itself, so it applies the same rules a real call
 * does: configured prices, the package snapshot, and the dated pricing
 * bases. The models checked are the ones that run: every agent uses its
 * provider's cheapest text model (#[UseCheapestModel]), and embeddings use
 * the embedding provider's default model.
 *
 * Answers with provider and model names only, never prices, so callers
 * outside the cost area stay clear of cost data (spec 017 FR-032).
 */
class AiPriceCoverage
{
    public function __construct(private readonly AiCostRecorder $recorder) {}

    /**
     * @return list<string> the `provider:model` pairs that would be logged as estimates
     */
    public function unpriced(): array
    {
        $text = (string) config('ai.default');
        $embeddings = (string) config('ai.default_for_embeddings');

        $checks = [
            [$text, fn () => Ai::textProvider($text)->cheapestTextModel(), AiOperation::CHAT, 1],
            [$embeddings, fn () => Ai::embeddingProvider($embeddings)->defaultEmbeddingsModel(), AiOperation::EMBEDDING, 0],
        ];

        $unpriced = [];

        foreach ($checks as [$provider, $model, $operation, $output]) {
            try {
                $model = $model();
            } catch (\Throwable) {
                $unpriced[] = "{$provider} (its model could not be resolved)";

                continue;
            }

            $priced = $this->recorder->price($provider, $model, $operation, true, [
                'promptTokens' => 1_000,
                'completionTokens' => $output * 1_000,
                'cacheReadInputTokens' => 0,
                'cacheWriteInputTokens' => 0,
                'reasoningTokens' => 0,
            ], now());

            if ($priced['estimated']) {
                $unpriced[] = "{$provider}:{$model}";
            }
        }

        return array_values(array_unique($unpriced));
    }
}
