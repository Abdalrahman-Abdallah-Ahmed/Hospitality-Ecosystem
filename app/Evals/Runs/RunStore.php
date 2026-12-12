<?php

namespace App\Evals\Runs;

use Illuminate\Support\Facades\File;
use InvalidArgumentException;

/**
 * Saved runs (storage/app/evals/runs, git-ignored) and the committed
 * baselines (evals/baselines), read and written as JSON
 * (contracts/run-file.md).
 */
class RunStore
{
    /** A run id or agent name: no dots or slashes, so never a way out of its folder. */
    private const NAME = '[A-Za-z0-9][A-Za-z0-9_-]*';

    public const SCHEMA = 1;

    private const JSON = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /**
     * Saved runs, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $files = glob($this->runsPath().'/*.json') ?: [];
        rsort($files);

        return array_values(array_filter(array_map(fn (string $file) => $this->read($file), $files)));
    }

    /**
     * A run by id, or "baseline:<agent>".
     *
     * @return array<string, mixed>
     */
    public function load(string $id): array
    {
        // The id becomes part of a path: only a run id, or a baseline's agent
        // name, may reach the file system.
        if (! preg_match('/^(baseline:)?'.self::NAME.'$/', $id)) {
            throw new InvalidArgumentException("\"{$id}\" is not a run id.");
        }

        if (str_starts_with($id, 'baseline:')) {
            return $this->baseline(substr($id, 9)) ?? throw new InvalidArgumentException('There is no baseline for '.substr($id, 9).'.');
        }

        return $this->read($this->runsPath()."/{$id}.json") ?? throw new InvalidArgumentException("There is no saved run \"{$id}\".");
    }

    public function latest(?string $agent = null): ?array
    {
        foreach ($this->list() as $run) {
            if ($agent === null || in_array($agent, array_keys($run['fingerprint']['agents'] ?? []), true)) {
                return $run;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $run
     */
    public function save(array $run): string
    {
        return $this->write($this->runsPath()."/{$run['id']}.json", $run);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function baseline(string $agent): ?array
    {
        if (! preg_match('/^'.self::NAME.'$/', $agent)) {
            throw new InvalidArgumentException("\"{$agent}\" is not an agent name.");
        }

        return $this->read($this->baselinesPath()."/{$agent}.json");
    }

    /**
     * Make the run's cases of one agent that agent's baseline, replacing the
     * previous one (FR-021). Returns the file written, for the developer to
     * commit.
     *
     * @param  array<string, mixed>  $run
     */
    public function markBaseline(array $run, string $agent): string
    {
        $cases = array_values(array_filter($run['cases'] ?? [], fn (array $case) => $case['agent'] === $agent));

        $baseline = [
            ...$run,
            'fingerprint' => [
                ...$run['fingerprint'],
                'agents' => array_intersect_key($run['fingerprint']['agents'] ?? [], [$agent => true]),
            ],
            'options' => [...$run['options'], 'agents' => [$agent]],
            'totals' => RunResult::totalsOf($cases),
            'skipped_for_spend' => [],
            'cases' => $cases,
            'baseline' => [
                'agent' => $agent,
                'source_run_id' => $run['id'],
                'marked_at' => now()->toIso8601String(),
            ],
        ];

        return $this->write($this->baselinesPath()."/{$agent}.json", $baseline);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function read(string $file): ?array
    {
        $data = is_file($file) ? File::json($file) : null;

        return is_array($data) ? $data : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function write(string $file, array $data): string
    {
        File::ensureDirectoryExists(dirname($file));
        File::put($file, json_encode($data, self::JSON)."\n");

        return $file;
    }

    private function runsPath(): string
    {
        return (string) config('evals.paths.runs');
    }

    private function baselinesPath(): string
    {
        return (string) config('evals.paths.baselines');
    }
}
