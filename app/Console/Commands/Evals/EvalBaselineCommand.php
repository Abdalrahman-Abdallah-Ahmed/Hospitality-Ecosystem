<?php

namespace App\Console\Commands\Evals;

use App\Evals\Runs\RunStore;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Makes a saved run the baseline of its agents (spec 040, FR-021): copies its
 * cases to evals/baselines/<agent>.json, to commit with the change it
 * measures. A run with errored or invalid cases, or made on another model,
 * is not a baseline.
 */
class EvalBaselineCommand extends Command
{
    protected $signature = 'eval:baseline
        {run : the run id}
        {--agent=* : only these agents (default: every agent of the run)}
        {--force : accept a run made with --model or --provider, or one that did not finish}';

    protected $description = 'Make a saved AI evaluation run the baseline';

    public function handle(RunStore $store): int
    {
        try {
            $run = $store->load((string) $this->argument('run'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        // An interrupted run holds only the cases it reached: as a baseline it
        // would stop the others from ever being reported as regressions.
        if (($run['finished_at'] ?? null) === null && ! $this->option('force')) {
            $this->error('This run did not finish, so it holds only some of the cases. Use --force to make it the baseline anyway.');

            return self::FAILURE;
        }

        if (($run['options']['model_override'] ?? false) && ! $this->option('force')) {
            $this->error('This run used --model or --provider, so it does not measure production. Use --force to make it the baseline anyway.');

            return self::FAILURE;
        }

        $agents = (array) $this->option('agent') ?: array_keys($run['fingerprint']['agents'] ?? []);
        $status = self::SUCCESS;

        foreach ($agents as $agent) {
            $cases = collect($run['cases'] ?? [])->where('agent', $agent);
            $bad = $cases->whereIn('verdict', ['errored', 'invalid', 'skipped'])->pluck('case_id');

            $problem = match (true) {
                $cases->isEmpty() => 'the run has no case of this agent.',
                $bad->isNotEmpty() => 'not a baseline, these cases did not finish: '.$bad->implode(', '),
                default => null,
            };

            if ($problem !== null) {
                $this->error("{$agent}: {$problem}");
                $status = self::FAILURE;

                continue;
            }

            $this->info('Written: '.$store->markBaseline($run, $agent));
        }

        if ($status === self::SUCCESS) {
            $this->line('Commit the baseline file(s) with the change they measure.');
        }

        return $status;
    }
}
