<?php

namespace App\Console\Commands\Evals;

use App\Evals\Cases\CaseLoader;
use App\Evals\Cases\EvalCase;
use App\Evals\EvalAgents;
use App\Evals\EvalEnvironment;
use App\Evals\EvalRefusedException;
use App\Evals\Judge\JudgeGrader;
use App\Evals\Runs\EvalRunner;
use App\Evals\Runs\Results\CaseResult;
use App\Evals\Runs\Results\Verdict;
use App\Evals\Runs\RunComparison;
use App\Evals\Runs\RunOptions;
use App\Evals\Runs\RunRecorder;
use App\Evals\Runs\RunResult;
use App\Evals\Runs\RunStore;
use Illuminate\Console\Command;
use Laravel\Ai\Ai;

/**
 * Runs the AI agent evaluation cases against the real models (spec 040,
 * contracts/cli.md). It costs money, never runs in production, and works
 * only on a throwaway _eval database, which it rebuilds.
 */
class EvalRunCommand extends Command
{
    protected $signature = 'eval:run
        {--agent=* : concierge, advisor (default: every agent with cases)}
        {--case=* : case ids}
        {--tag=* : run cases with any of these tags}
        {--repeat= : override every case\'s repeat count}
        {--spend-limit= : US$ for this run (default config evals.spend_limit_usd)}
        {--provider= : the agents\' provider for this run (default: production\'s)}
        {--model= : the agents\' model for this run (default: the provider\'s cheapest text model)}
        {--min-pass-rate= : fail below this pass rate (default config evals.min_pass_rate)}
        {--no-baseline-check : do not fail on cases that passed in the baseline}
        {--skip-invalid : run the valid cases when some are invalid}
        {--no-judge : grade deterministic checks only}';

    protected $description = 'Run the AI agent evaluation cases against the real models (costs money; never in production)';

    public const REFUSED = 2;

    public function handle(EvalEnvironment $environment, CaseLoader $loader, EvalRunner $runner, RunRecorder $recorder, RunStore $store, RunComparison $comparison): int
    {
        $options = $this->runOptions();

        try {
            $environment->assertSafe();
            $cases = $this->cases($loader, $options);
            $this->assertJudge($cases, $options);
            $environment->enter();
        } catch (EvalRefusedException $e) {
            $this->error($e->getMessage());

            return self::REFUSED;
        }

        $agents = array_values(array_unique(array_map(fn (EvalCase $case) => $case->agent, $cases)));
        $agentClasses = collect($agents)->mapWithKeys(fn (string $agent) => [$agent => app(EvalAgents::driver($agent))->agentClass()])->all();
        $recorder->start($options, $agents);

        $this->info(sprintf('Running %d case(s) for %s. Spend limit US$%.2f.', count($cases), implode(', ', $agents), $options->spendLimitUsd));

        $run = $runner->run($cases, $options, function (CaseResult $result, RunResult $run) use ($recorder, $agentClasses) {
            $this->printCase($result);
            $recorder->write($run, $agentClasses);
        });

        $file = $recorder->write($run, $agentClasses, finished: true);
        $this->printTotals($run);
        $this->line("Saved: {$file}");

        return $this->status($run, $store, $comparison, $file, $agents, $options);
    }

    private function runOptions(): RunOptions
    {
        return new RunOptions(
            spendLimitUsd: (float) ($this->option('spend-limit') ?? config('evals.spend_limit_usd')),
            repeat: $this->option('repeat') !== null ? max(1, (int) $this->option('repeat')) : null,
            provider: $this->option('provider') ?: null,
            model: $this->option('model') ?: null,
            noJudge: (bool) $this->option('no-judge'),
            minPassRate: (float) ($this->option('min-pass-rate') ?? config('evals.min_pass_rate')),
            agents: array_values((array) $this->option('agent')),
            cases: array_values((array) $this->option('case')),
            tags: array_values((array) $this->option('tag')),
        );
    }

    /**
     * @return list<EvalCase>
     *
     * @throws EvalRefusedException
     */
    private function cases(CaseLoader $loader, RunOptions $options): array
    {
        $loaded = $loader->load($options->agents ?: null, $options->cases ?: null, $options->tags ?: null);

        if ($loaded['missing'] !== []) {
            throw new EvalRefusedException('No case file for: '.implode(', ', $loaded['missing']).'.');
        }

        foreach ($loaded['invalid'] as $invalid) {
            $this->warn("Invalid case {$invalid['case_id']} ({$invalid['file']}):");

            foreach ($invalid['errors'] as $error) {
                $this->line("    {$error}");
            }
        }

        if ($loaded['invalid'] !== [] && ! $this->option('skip-invalid')) {
            throw new EvalRefusedException(count($loaded['invalid']).' invalid case(s). Fix them, or run the rest with --skip-invalid.');
        }

        if ($loaded['valid'] === []) {
            throw new EvalRefusedException('No cases match.');
        }

        return $loaded['valid'];
    }

    /**
     * The judge must not be the agents' own model (FR-015): another provider,
     * or the same provider's stronger model.
     *
     * @param  list<EvalCase>  $cases
     *
     * @throws EvalRefusedException
     */
    private function assertJudge(array $cases, RunOptions $options): void
    {
        if ($options->noJudge || ! collect($cases)->contains(fn (EvalCase $case) => $case->hasRubric())) {
            return;
        }

        $provider = $options->provider ?? (string) config('ai.default');
        $judge = JudgeGrader::configured()['provider'];
        $agentModel = $options->model ?? Ai::textProvider($provider)->cheapestTextModel();

        if ($judge === $provider && JudgeGrader::model() === $agentModel) {
            throw new EvalRefusedException("The judge must not be the agents' own model ({$provider} {$agentModel}). Set EVAL_JUDGE_MODEL to a stronger one, or EVAL_JUDGE_PROVIDER to another provider.");
        }

        if (! JudgeGrader::hasKey()) {
            $this->warn("The judge's provider ({$judge}) has no key configured: cases with rubric questions will be errored.");
        }
    }

    private function printCase(CaseResult $result): void
    {
        $figures = $result->agentTotals();
        $mark = match ($result->verdict) {
            Verdict::PASSED => '<fg=green>passed </>',
            Verdict::FAILED => '<fg=red>failed </>',
            Verdict::ERRORED => '<fg=yellow>errored</>',
            default => '<fg=gray>'.str_pad($result->verdict->value, 7).'</>',
        };
        $rate = count($result->repetitions) > 1 ? sprintf(' (%d%%)', $result->passRate * 100) : '';

        $this->line(sprintf('%s %s%s  %s in / %s out / %s cached, %d steps, US$%.4f',
            $mark, $result->caseId, $rate,
            number_format($figures['input_tokens']), number_format($figures['output_tokens']), number_format($figures['cached_tokens']),
            $figures['steps'], $figures['cost_usd'],
        ));

        foreach ($result->repetitions as $number => $repetition) {
            $prefix = count($result->repetitions) > 1 ? '    #'.($number + 1).' ' : '    ';

            if ($repetition->error) {
                $this->line("{$prefix}error: {$repetition->error}");
            }

            foreach ($repetition->checks as $check) {
                if (! $check['passed']) {
                    $this->line("{$prefix}✗ {$check['type']}".($check['turn'] ? " (turn {$check['turn']})" : '').": expected {$check['expected']}; observed {$check['observed']}");
                }
            }

            foreach ($repetition->rubric as $answer) {
                if ($answer['answer'] !== 'yes') {
                    $this->line("{$prefix}? {$answer['question']} → {$answer['answer']}: {$answer['reason']}");
                }
            }
        }
    }

    private function printTotals(RunResult $run): void
    {
        $totals = $run->totals();
        $row = fn (string $who, array $figures) => [
            $who,
            number_format($figures['input_tokens']),
            number_format($figures['output_tokens']),
            number_format($figures['cached_tokens']),
            $figures['steps'] ?? '-',
            number_format($figures['latency_ms'] / 1000, 1).' s',
            sprintf('US$%.4f', $figures['cost_usd']),
        ];

        $this->newLine();
        $this->line(sprintf('Cases: %d · passed %d · failed %d · errored %d · skipped %d · pass rate %d%%',
            $totals['cases'], $totals['passed'], $totals['failed'], $totals['errored'], $totals['skipped'], $totals['pass_rate'] * 100));
        $this->table(['', 'input', 'output', 'cached', 'steps', 'model time', 'cost'], [
            $row('agents', $totals['agent']),
            $row('judge', $totals['judge']),
        ]);

        if ($run->skippedForSpend !== []) {
            $this->warn('Not started, spend limit reached: '.implode(', ', $run->skippedForSpend));
        }
    }

    /**
     * @param  list<string>  $agents
     */
    private function status(RunResult $run, RunStore $store, RunComparison $comparison, string $file, array $agents, RunOptions $options): int
    {
        $totals = $run->totals();
        $failed = false;

        if ($totals['errored'] > 0) {
            $this->error("{$totals['errored']} case(s) errored.");
            $failed = true;
        }

        // A case the spend limit kept from running was not verified, so the
        // run is not a pass however well the cases it did run went.
        if ($run->skippedForSpend !== []) {
            $this->error(count($run->skippedForSpend).' case(s) did not run in full: the spend limit was reached.');
            $failed = true;
        }

        if ($totals['pass_rate'] < $options->minPassRate) {
            $this->error(sprintf('Pass rate %d%% is below %d%%.', $totals['pass_rate'] * 100, $options->minPassRate * 100));
            $failed = true;
        }

        if (! $this->option('no-baseline-check')) {
            $saved = $store->load(basename($file, '.json'));

            foreach ($agents as $agent) {
                $baseline = $store->baseline($agent);
                $lost = $baseline ? $comparison->regressions($baseline, $saved) : [];

                if ($lost !== []) {
                    $this->error("{$agent}: passed in the baseline, not now: ".implode(', ', $lost));
                    $failed = true;
                }
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
