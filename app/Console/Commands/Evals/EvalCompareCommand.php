<?php

namespace App\Console\Commands\Evals;

use App\Evals\Runs\RunComparison;
use App\Evals\Runs\RunStore;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Compares two saved runs, or a run with the agent's baseline (spec 040,
 * FR-022; contracts/cli.md). Exits 1 when a case both ran went from passed to
 * failed or errored.
 */
class EvalCompareCommand extends Command
{
    protected $signature = 'eval:compare
        {a? : a run id, or "baseline" (default: the baseline)}
        {b? : a run id (default: the latest run)}
        {--agent= : whose baseline (default: the run\'s only agent)}';

    protected $description = 'Compare two AI evaluation runs, or a run with the baseline';

    public function handle(RunStore $store, RunComparison $comparison): int
    {
        try {
            [$a, $b] = $this->runs($store);
            $result = $comparison->compare($a, $b);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("A: {$a['id']}".(isset($a['baseline']) ? " (baseline of {$a['baseline']['agent']})" : ''));
        $this->info("B: {$b['id']}");

        foreach ($result['warnings'] as $warning) {
            $this->warn($warning);
        }

        $this->newLine();

        if ($result['changed'] === []) {
            $this->line('No case changed its verdict.');
        } else {
            $this->table(['case', 'A', 'B'], array_map(fn (array $row) => [$row['case_id'], $row['from'], $row['to']], $result['changed']));
        }

        foreach (['only_in_a' => 'Only in A', 'only_in_b' => 'Only in B'] as $key => $label) {
            if ($result[$key] !== []) {
                $this->line("{$label}: ".implode(', ', $result[$key]));
            }
        }

        $totals = $result['totals'];
        $this->newLine();
        $this->line('Totals over the '.(count($result['per_case'])).' case(s) both runs have:');
        $this->table(['', 'pass rate', 'input', 'output', 'cached', 'steps', 'tool calls', 'model time', 'cost'], [
            $this->row('A', $totals['a']['agent'], $totals['a']['pass_rate']),
            $this->row('B', $totals['b']['agent'], $totals['b']['pass_rate']),
            $this->row('B − A', $totals['diff'], $totals['diff']['pass_rate'], signed: true),
        ]);

        $this->line('Input tokens per turn (input + cached):');
        $this->table(['agent', 'A', 'B', 'change'], array_map(fn (string $agent, array $figures) => [
            $agent,
            number_format($figures['a']),
            number_format($figures['b']),
            $figures['change_pct'] === null ? '—' : sprintf('%+.1f%%', $figures['change_pct']),
        ], array_keys($result['per_turn']), $result['per_turn']));
        $this->line(sprintf('Cost per run: US$%.4f → US$%.4f', $totals['a']['agent']['cost_usd'], $totals['b']['agent']['cost_usd']));

        $this->line('Guardrails (spec 042): replies repaired or replaced, and model calls per turn no guard acted on:');
        $this->table(['agent', 'run', 'turns', 'repaired', 'replaced', 'calls per clean turn'], collect($result['guards'])
            ->flatMap(fn (array $sides, string $agent) => collect($sides)->map(fn (array $figures, string $side) => [
                $agent,
                strtoupper($side),
                $figures['turns'],
                sprintf('%.1f%%', $figures['repaired_pct']),
                sprintf('%.1f%%', $figures['replaced_pct']),
                number_format($figures['calls_per_clean_turn'], 2),
            ])->values())
            ->all());

        $this->table(['case', 'verdict', 'Δ input', 'Δ output', 'Δ cached', 'Δ steps', 'Δ cost'], array_map(fn (array $case) => [
            $case['case_id'],
            $case['verdict_a'] === $case['verdict_b'] ? $case['verdict_b'] : "{$case['verdict_a']} → {$case['verdict_b']}",
            $this->signed($case['diff']['input_tokens']),
            $this->signed($case['diff']['output_tokens']),
            $this->signed($case['diff']['cached_tokens']),
            $this->signed($case['diff']['steps']),
            sprintf('%+.4f', $case['diff']['cost_usd']),
        ], $result['per_case']));

        return $comparison->regressions($a, $b) === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function runs(RunStore $store): array
    {
        $a = $this->argument('a');
        $b = $this->argument('b');

        // One argument: that run against the baseline.
        if ($a !== null && $a !== 'baseline' && $b === null) {
            [$a, $b] = ['baseline', $a];
        }

        $later = $b !== null ? $store->load($b) : ($store->latest($this->option('agent')) ?? throw new InvalidArgumentException('There are no saved runs.'));

        if ($a === null || $a === 'baseline') {
            $agent = $this->option('agent') ?? $this->onlyAgent($later);

            return [$store->load("baseline:{$agent}"), $later];
        }

        return [$store->load($a), $later];
    }

    /**
     * @param  array<string, mixed>  $run
     */
    private function onlyAgent(array $run): string
    {
        $agents = array_keys($run['fingerprint']['agents'] ?? []);

        return count($agents) === 1
            ? $agents[0]
            : throw new InvalidArgumentException('The run covers '.implode(' and ', $agents).': name one with --agent to compare with its baseline.');
    }

    /**
     * @param  array<string, int|float>  $figures
     * @return list<string>
     */
    private function row(string $label, array $figures, float $passRate, bool $signed = false): array
    {
        $number = fn (int|float $value) => $signed ? $this->signed($value) : number_format($value);

        return [
            $label,
            $signed ? sprintf('%+d pts', $passRate * 100) : sprintf('%d%%', $passRate * 100),
            $number($figures['input_tokens']),
            $number($figures['output_tokens']),
            $number($figures['cached_tokens']),
            $number($figures['steps']),
            $number($figures['tool_calls']),
            ($signed ? sprintf('%+.1f', $figures['latency_ms'] / 1000) : number_format($figures['latency_ms'] / 1000, 1)).' s',
            $signed ? sprintf('%+.4f', $figures['cost_usd']) : sprintf('US$%.4f', $figures['cost_usd']),
        ];
    }

    private function signed(int|float $value): string
    {
        return ($value > 0 ? '+' : '').number_format($value);
    }
}
