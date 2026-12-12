<?php

namespace App\Evals\Runs;

/**
 * How one evaluation run behaves (contracts/cli.md, eval:run options).
 */
final readonly class RunOptions
{
    /**
     * @param  list<string>  $agents
     * @param  list<string>  $cases
     * @param  list<string>  $tags
     */
    public function __construct(
        public float $spendLimitUsd = 2.0,
        public ?int $repeat = null,
        public ?string $provider = null,
        public ?string $model = null,
        public bool $noJudge = false,
        public float $minPassRate = 0.9,
        public array $agents = [],
        public array $cases = [],
        public array $tags = [],
    ) {}

    public function overridesModel(): bool
    {
        return $this->provider !== null || $this->model !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'agents' => $this->agents,
            'cases' => $this->cases,
            'tags' => $this->tags,
            'repeat' => $this->repeat,
            'spend_limit_usd' => $this->spendLimitUsd,
            'min_pass_rate' => $this->minPassRate,
            'model_override' => $this->overridesModel(),
            'provider' => $this->provider,
            'model' => $this->model,
            'no_judge' => $this->noJudge,
        ];
    }
}
