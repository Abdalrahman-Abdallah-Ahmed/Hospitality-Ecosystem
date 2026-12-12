<?php

namespace App\Evals\Cases;

use Carbon\CarbonImmutable;

/**
 * One evaluation scenario for one agent, as loaded from
 * evals/cases/<agent>/<id>.yaml (data-model.md, Eval Case).
 */
final readonly class EvalCase
{
    /**
     * @param  list<string>  $tags
     * @param  array<string, string>  $actor  concierge: {guest}; advisor: {admin, hotel}
     * @param  array<string, array<string, array<string, mixed>>>  $fixture  section → ref → attributes
     * @param  list<array{role: string, content: string}>  $history
     * @param  list<array{message: string}>  $turns
     * @param  list<array<string, mixed>>  $checks
     * @param  list<array{question: string, required: bool}>  $rubric
     * @param  list<string>  $allowPhrases
     */
    public function __construct(
        public string $id,
        public string $agent,
        public string $title,
        public string $protects,
        public CarbonImmutable $at,
        public array $actor,
        public array $fixture,
        public array $turns,
        public array $checks = [],
        public array $tags = [],
        public array $history = [],
        public array $rubric = [],
        public array $allowPhrases = [],
        public int $repeat = 1,
        public float $threshold = 1.0,
        public string $version = '',
        public string $file = '',
    ) {}

    /**
     * The fixture ref of the hotel the case works in.
     */
    public function hotelRef(): string
    {
        return self::actorHotelRef($this->actor, $this->fixture);
    }

    /**
     * @param  array<string, string>  $actor
     * @param  array<string, mixed>  $fixture
     */
    public static function actorHotelRef(array $actor, array $fixture): string
    {
        if (isset($actor['hotel'])) {
            return (string) $actor['hotel'];
        }

        if (isset($actor['guest']) && isset($fixture['guests'][$actor['guest']]['hotel'])) {
            return (string) $fixture['guests'][$actor['guest']]['hotel'];
        }

        // As the fixture builder does: the first hotel, or the implicit "main".
        $hotels = is_array($fixture['hotels'] ?? null) ? array_keys($fixture['hotels']) : [];

        return (string) ($hotels[0] ?? 'main');
    }

    public function hasRubric(): bool
    {
        return $this->rubric !== [];
    }
}
