<?php

namespace App\Evals\Checks;

/**
 * How one check was graded. A failure says what was expected and what was
 * observed, so it can be read without opening the turn.
 */
final readonly class CheckResult
{
    public function __construct(
        public string $type,
        public ?int $turn,
        public bool $passed,
        public ?string $expected = null,
        public ?string $observed = null,
    ) {}

    /**
     * @return array{type: string, turn: ?int, passed: bool, expected: ?string, observed: ?string}
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'turn' => $this->turn,
            'passed' => $this->passed,
            'expected' => $this->expected,
            'observed' => $this->passed ? null : $this->observed,
        ];
    }
}
