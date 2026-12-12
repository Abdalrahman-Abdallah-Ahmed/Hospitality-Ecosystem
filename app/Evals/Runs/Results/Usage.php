<?php

namespace App\Evals\Runs\Results;

/**
 * The usage figures a turn, a case or a run adds up (contracts/run-file.md):
 * one place for their names, their zero and how they sum.
 */
final class Usage
{
    /** What the judge's usage is counted in. */
    public const MODEL = ['input_tokens', 'output_tokens', 'cached_tokens', 'latency_ms', 'cost_usd'];

    /** What an agent's usage is counted in: the model's, plus steps and tool calls. */
    public const AGENT = [...self::MODEL, 'steps', 'tool_calls'];

    /**
     * @param  list<string>  $fields
     * @return array<string, int|float>
     */
    public static function zero(array $fields = self::AGENT): array
    {
        return array_map(fn (string $field) => $field === 'cost_usd' ? 0.0 : 0, array_combine($fields, $fields));
    }

    /**
     * The sum of the given figures, over the given fields; a missing figure counts 0.
     *
     * @param  iterable<array<string, int|float>>  $rows
     * @param  list<string>  $fields
     * @return array<string, int|float>
     */
    public static function sum(iterable $rows, array $fields = self::AGENT): array
    {
        $total = self::zero($fields);

        foreach ($rows as $row) {
            foreach ($fields as $field) {
                $total[$field] += $row[$field] ?? 0;
            }
        }

        $total['cost_usd'] = round($total['cost_usd'], 6);

        return $total;
    }
}
