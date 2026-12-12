<?php

namespace App\Evals\Checks;

use App\Evals\Fixtures\FixtureRefs;
use App\Evals\Runs\Results\TurnRecord;

/**
 * A check of one turn, written as an array in the case file: the turn it
 * names (the last by default) and how to compare values that may be refs.
 */
abstract class TurnCheck implements Check
{
    /**
     * @param  array<string, mixed>  $spec
     */
    public function __construct(protected readonly array $spec) {}

    protected function type(): string
    {
        return (string) $this->spec['type'];
    }

    /**
     * @param  list<TurnRecord>  $turns
     */
    protected function turnNumber(array $turns): int
    {
        return (int) ($this->spec['turn'] ?? count($turns));
    }

    /**
     * @param  list<TurnRecord>  $turns
     */
    protected function turn(array $turns): TurnRecord
    {
        return $turns[$this->turnNumber($turns) - 1];
    }

    /**
     * @param  list<TurnRecord>  $turns
     */
    protected function result(array $turns, bool $passed, string $expected, ?string $observed = null): CheckResult
    {
        return new CheckResult($this->type(), $this->turnNumber($turns), $passed, $expected, $observed);
    }

    /**
     * Whether an actual value matches an expected one: strings case-blind,
     * numbers by value, and a fixture ref matching the record's id.
     */
    public static function same(mixed $actual, mixed $expected, FixtureRefs $refs): bool
    {
        if (is_string($expected) && $refs->has($expected) && (string) $actual === $refs->id($expected)) {
            return true;
        }

        if (is_numeric($actual) && is_numeric($expected)) {
            return (float) $actual === (float) $expected;
        }

        $actual = self::plain($actual);

        if (is_scalar($actual) && is_scalar($expected)) {
            return mb_strtolower(trim((string) $actual)) === mb_strtolower(trim((string) $expected));
        }

        return json_encode($actual) === json_encode($expected);
    }

    /**
     * An enum as its stored value; anything else as it is.
     */
    public static function plain(mixed $value): mixed
    {
        return $value instanceof \BackedEnum ? $value->value : $value;
    }

    public static function show(mixed $value): string
    {
        return is_scalar($value) || $value === null ? var_export($value, true) : (string) json_encode($value, JSON_UNESCAPED_UNICODE);
    }
}
