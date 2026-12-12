<?php

namespace App\Console\Commands\Evals;

use App\Evals\Runs\RunStore;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Shows one saved run in full, or one case of it (spec 040, FR-020): every
 * turn's message, reply, tool calls, confirmations, checks and figures.
 */
class EvalShowCommand extends Command
{
    protected $signature = 'eval:show {run : a run id, or baseline:<agent>} {--case= : one case of the run}';

    protected $description = 'Show a saved AI evaluation run';

    public function handle(RunStore $store): int
    {
        try {
            $run = $store->load((string) $this->argument('run'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $cases = collect($run['cases'] ?? []);

        if ($id = $this->option('case')) {
            $cases = $cases->where('case_id', $id);

            if ($cases->isEmpty()) {
                $this->error("The run has no case \"{$id}\".");

                return self::FAILURE;
            }
        }

        $this->info("Run {$run['id']} · started {$run['started_at']} · ".($run['fingerprint']['git_commit'] ?? 'no commit').(($run['fingerprint']['git_dirty'] ?? false) ? ' (uncommitted changes)' : ''));

        foreach ($run['fingerprint']['agents'] ?? [] as $agent => $fingerprint) {
            $this->line("  {$agent}: {$fingerprint['provider']} / {$fingerprint['model']}");
        }

        foreach ($cases as $case) {
            $this->newLine();
            $this->line("<options=bold>{$case['case_id']}</> · {$case['verdict']}".(count($case['repetitions']) > 1 ? " · pass rate {$case['pass_rate']}" : ''));

            foreach ($case['repetitions'] as $number => $repetition) {
                if (count($case['repetitions']) > 1) {
                    $this->line('  Repetition '.($number + 1).": {$repetition['verdict']}");
                }

                if ($repetition['error']) {
                    $this->line("  <fg=yellow>error: {$repetition['error']}</>");
                }

                foreach ($repetition['turns'] as $index => $turn) {
                    $this->line('  <fg=cyan>User '.($index + 1).':</> '.$turn['message']);

                    foreach ($turn['tool_calls'] as $call) {
                        $this->line("    → {$call['name']} ".json_encode($call['arguments'], JSON_UNESCAPED_UNICODE).' '.($call['ok'] ? 'ok' : '<fg=red>refused</>'));
                        $this->line('      '.str_replace("\n", ' ', $call['result_excerpt']));
                    }

                    foreach ($turn['pending_approvals'] as $pending) {
                        $this->line("    ⏸ waiting: {$pending['name']} ({$pending['summary']})");
                    }

                    $this->line('  <fg=cyan>Reply:</> '.$turn['reply']);

                    foreach ($turn['agents'] as $agent => $usage) {
                        $this->line(sprintf('    %s: %d call(s), %d steps, %s in / %s out / %s cached, US$%.4f',
                            $agent, $usage['calls'], $usage['steps'], number_format($usage['input_tokens']), number_format($usage['output_tokens']), number_format($usage['cached_tokens']), $usage['cost_usd']));
                    }
                }

                foreach ($repetition['checks'] as $check) {
                    $this->line('  '.($check['passed'] ? '<fg=green>✓</>' : '<fg=red>✗</>')." {$check['type']}: {$check['expected']}".($check['passed'] ? '' : "; observed {$check['observed']}"));
                }

                foreach ($repetition['rubric'] as $answer) {
                    $this->line("  ? {$answer['question']} → {$answer['answer']}: {$answer['reason']}");
                }
            }
        }

        return self::SUCCESS;
    }
}
