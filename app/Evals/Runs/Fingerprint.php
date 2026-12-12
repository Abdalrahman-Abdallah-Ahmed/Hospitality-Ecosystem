<?php

namespace App\Evals\Runs;

use App\Evals\Runs\Results\CaseResult;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * What a run ran against (spec 040, FR-019; research R10): per agent, hashes
 * of the instructions and tools it was sent and the model that answered,
 * plus the code version. Two runs with different fingerprints measured
 * different things.
 *
 * Instructions differ per case (the guest's name, memories, persona), so an
 * agent's hash is the hash of its turns' hashes over the run's cases.
 */
class Fingerprint
{
    /**
     * @param  list<array{name: string, description: string, schema: array<string, mixed>}>  $tools  sorted by name
     * @return array{instructions_hash: string, tools_hash: string}
     */
    public function forTurn(string $instructions, array $tools): array
    {
        return [
            'instructions_hash' => hash('sha256', $instructions),
            'tools_hash' => hash('sha256', implode("\n", array_map(
                fn (array $tool) => $tool['name'].'|'.$tool['description'].'|'.json_encode($tool['schema']),
                $tools,
            ))),
        ];
    }

    /**
     * @param  list<CaseResult>  $results
     * @param  array<string, class-string>  $agentClasses  agent name → the agent under test's class
     * @param  array{git_commit: ?string, git_dirty: ?bool}  $code  from code(), read once per run
     * @return array<string, mixed>
     */
    public function forRun(array $results, array $agentClasses, array $code, string $judgeProvider, ?string $judgeModel): array
    {
        $agents = [];

        foreach (collect($results)->groupBy('agent') as $agent => $caseResults) {
            $turns = $caseResults->flatMap(fn (CaseResult $result) => collect($result->repetitions)->flatMap->turns);
            $class = class_basename($agentClasses[$agent] ?? '');
            $usage = $turns->map(fn ($turn) => $turn->agents[$class] ?? null)->filter();

            $agents[$agent] = [
                'provider' => $usage->pluck('provider')->filter()->first(),
                'model' => $usage->pluck('model')->filter()->first(),
                'instructions_hash' => hash('sha256', $turns->pluck('instructionsHash')->filter()->sort()->implode(',')),
                'tools_hash' => hash('sha256', $turns->pluck('toolsHash')->filter()->sort()->implode(',')),
            ];
        }

        return [
            ...$code,
            'judge' => ['provider' => $judgeProvider, 'model' => $judgeModel],
            'agents' => $agents,
        ];
    }

    /**
     * The code version: the commit, and whether the tree had uncommitted
     * changes. Two git processes, so read once per run.
     *
     * @return array{git_commit: ?string, git_dirty: ?bool}
     */
    public function code(): array
    {
        $status = $this->git(['status', '--porcelain']);

        return [
            'git_commit' => $this->git(['rev-parse', '--short', 'HEAD']),
            'git_dirty' => $status === null ? null : $status !== '',
        ];
    }

    /**
     * @param  list<string>  $arguments
     */
    private function git(array $arguments): ?string
    {
        try {
            $result = Process::path(base_path())->run(['git', ...$arguments]);

            return $result->successful() ? trim($result->output()) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
