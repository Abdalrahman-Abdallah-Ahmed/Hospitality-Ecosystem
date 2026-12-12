<?php

namespace App\Console\Commands\Evals;

use App\Evals\EvalAgents;
use App\Evals\Runs\RunStore;
use Illuminate\Console\Command;

/**
 * Lists saved evaluation runs, newest first (contracts/cli.md). Reads files
 * only; touches no database.
 */
class EvalListCommand extends Command
{
    protected $signature = 'eval:list {--agent=* : only runs of these agents}';

    protected $description = 'List saved AI evaluation runs';

    public function handle(RunStore $store): int
    {
        $agents = (array) $this->option('agent');
        $baselines = [];

        foreach (EvalAgents::names() as $agent) {
            if ($baseline = $store->baseline($agent)) {
                $baselines[$baseline['baseline']['source_run_id'] ?? ''][] = $agent;
            }
        }

        $rows = [];

        foreach ($store->list() as $run) {
            $runAgents = array_keys($run['fingerprint']['agents'] ?? []);

            if ($agents && array_intersect($agents, $runAgents) === []) {
                continue;
            }

            $rows[] = [
                $run['id'],
                substr((string) $run['started_at'], 0, 16),
                implode(', ', $runAgents),
                $run['totals']['cases'] ?? 0,
                sprintf('%d%%', ($run['totals']['pass_rate'] ?? 0) * 100),
                sprintf('US$%.4f', ($run['totals']['agent']['cost_usd'] ?? 0) + ($run['totals']['judge']['cost_usd'] ?? 0)),
                collect($run['fingerprint']['agents'] ?? [])->pluck('model')->filter()->unique()->implode(', '),
                implode(', ', $baselines[$run['id']] ?? []),
            ];
        }

        if ($rows === []) {
            $this->info('No saved runs.');

            return self::SUCCESS;
        }

        $this->table(['run', 'started', 'agents', 'cases', 'pass rate', 'cost', 'model', 'baseline of'], $rows);

        return self::SUCCESS;
    }
}
