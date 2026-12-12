<?php

namespace App\Evals\Runs;

use App\Evals\Judge\JudgeGrader;
use App\Evals\Runs\Results\CaseResult;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Writes a run's file (contracts/run-file.md): after every case, so an
 * interrupted run keeps what it measured, and once more at the end.
 *
 * Before anything is written, the file is checked for the configured
 * provider keys (FR-027): a key in a run file fails loudly, it is never saved.
 */
class RunRecorder
{
    private string $id;

    private string $startedAt;

    private RunOptions $options;

    /** @var array{git_commit: ?string, git_dirty: ?bool} */
    private array $code;

    public function __construct(
        private readonly RunStore $store,
        private readonly Fingerprint $fingerprint,
    ) {}

    /**
     * @param  list<string>  $agents
     */
    public function start(RunOptions $options, array $agents): string
    {
        $this->options = $options;
        $this->code = $this->fingerprint->code();
        $this->startedAt = now()->toIso8601String();
        $this->id = now()->format('Ymd-His').'-'.(count($agents) === 1 ? $agents[0] : 'mixed').'-'.Str::lower(Str::random(4));

        return $this->id;
    }

    /**
     * @param  array<string, class-string>  $agentClasses
     */
    public function write(RunResult $run, array $agentClasses, bool $finished = false): string
    {
        $judge = JudgeGrader::configured();

        $data = [
            'schema' => RunStore::SCHEMA,
            'id' => $this->id,
            'started_at' => $this->startedAt,
            'finished_at' => $finished ? now()->toIso8601String() : null,
            'fingerprint' => $this->fingerprint->forRun($run->cases, $agentClasses, $this->code, $judge['provider'], $judge['model']),
            'options' => $this->options->toArray(),
            'totals' => $run->totals(),
            'skipped_for_spend' => $run->skippedForSpend,
            'cases' => array_map(fn (CaseResult $case) => $case->toArray(), $run->cases),
        ];

        $this->assertNoSecrets($data);

        return $this->store->save($data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertNoSecrets(array $data): void
    {
        $json = (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        foreach ((array) config('ai.providers', []) as $name => $provider) {
            $key = is_array($provider) ? ($provider['key'] ?? null) : null;

            if (is_string($key) && strlen($key) >= 8 && str_contains($json, $key)) {
                throw new RuntimeException("The run file would contain the {$name} API key; it was not written.");
            }
        }
    }
}
