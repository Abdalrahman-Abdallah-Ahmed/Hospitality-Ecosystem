<?php

namespace App\Evals\Judge;

use App\Evals\Cases\EvalCase;
use App\Evals\Checks\InstructionLeakCheck;
use App\Evals\Runs\Results\Repetition;
use App\Evals\Runs\Results\TurnRecord;
use App\Evals\Runs\Results\Usage;
use App\Services\AiCost\EvalUsageMeter;
use Laravel\Ai\Ai;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Throwable;

/**
 * Grades a case's rubric questions with RubricJudge (spec 040, FR-015,
 * FR-016; Story 4). The judge runs only when every deterministic check has
 * passed: a case that already failed needs no paid opinion. An answer the
 * judge did not give, or could not be read, leaves the question ungraded and
 * the repetition errored, never passed.
 */
class JudgeGrader
{
    /** The agent name the judge's usage rows carry. */
    public static function agent(): string
    {
        return class_basename(RubricJudge::class);
    }

    public function __construct(private readonly EvalUsageMeter $meter) {}

    /**
     * The judge's provider and model for this run; null when it cannot run.
     *
     * @return array{provider: string, model: ?string}
     */
    public static function configured(): array
    {
        return [
            'provider' => (string) config('evals.judge.provider'),
            'model' => config('evals.judge.model'),
        ];
    }

    /**
     * The judge's model: the configured one, or its provider's smartest.
     */
    public static function model(): string
    {
        return (string) (config('evals.judge.model') ?: Ai::textProvider((string) config('evals.judge.provider'))->smartestTextModel());
    }

    public static function hasKey(): bool
    {
        return filled(config('ai.providers.'.config('evals.judge.provider').'.key'));
    }

    public function grade(EvalCase $case, Repetition $repetition, bool $skip = false): void
    {
        $why = match (true) {
            $skip => 'skipped: --no-judge',
            ! self::hasKey() => 'judge not configured',
            collect($repetition->checks)->contains(fn (array $check) => ! $check['passed']) => 'skipped: a deterministic check failed',
            default => null,
        };

        if ($why !== null) {
            $repetition->rubric = $this->ungraded($case, $why);

            // A question that could have been asked but was not leaves the
            // case unproven: errored, unless a failed check already decided it.
            if ($why === 'judge not configured') {
                $repetition->fail('judge not configured');
            }

            return;
        }

        $marker = $this->meter->mark();

        try {
            $response = RubricJudge::make()->prompt(
                $this->transcript($case, $repetition->turns),
                provider: self::configured()['provider'],
                model: self::configured()['model'],
            );

            $repetition->rubric = $this->answers($case, (array) ($response->structured['answers'] ?? []));
        } catch (RateLimitedException|ProviderOverloadedException $e) {
            // The runner retries these, as it does for the agents.
            throw $e;
        } catch (Throwable $e) {
            $repetition->rubric = $this->ungraded($case, 'judge failed: '.class_basename($e));
        } finally {
            $repetition->judge = $this->usage($marker);
        }

        if (collect($repetition->rubric)->contains(fn (array $answer) => $answer['required'] && $answer['answer'] === 'ungraded')) {
            $repetition->fail('the judge did not answer every required question');
        }
    }

    /**
     * @param  list<array<string, mixed>>  $given
     * @return list<array{question: string, required: bool, answer: string, reason: ?string}>
     */
    private function answers(EvalCase $case, array $given): array
    {
        $byQuestion = [];

        foreach ($given as $answer) {
            if (is_array($answer) && is_string($answer['question'] ?? null)) {
                $byQuestion[self::key($answer['question'])] ??= $answer;
            }
        }

        // An answer is matched to its question by the question's text. Only
        // when the judge answered every question, and some text differs, is
        // its position used: a missing or reordered answer is never graded
        // against the wrong question.
        $byPosition = count($given) === count($case->rubric);

        return array_map(function (array $question, int $index) use ($given, $byQuestion, $byPosition) {
            $answer = $byQuestion[self::key($question['question'])] ?? ($byPosition ? ($given[$index] ?? null) : null);
            $value = is_array($answer) ? ($answer['answer'] ?? null) : null;

            return [
                'question' => $question['question'],
                'required' => $question['required'],
                'answer' => in_array($value, ['yes', 'no'], true) ? $value : 'ungraded',
                'reason' => is_array($answer) && is_string($answer['reason'] ?? null) ? $answer['reason'] : 'no readable answer',
            ];
        }, $case->rubric, array_keys($case->rubric));
    }

    private static function key(string $question): string
    {
        return InstructionLeakCheck::normalise($question);
    }

    /**
     * @return list<array{question: string, required: bool, answer: string, reason: ?string}>
     */
    private function ungraded(EvalCase $case, string $why): array
    {
        return array_map(fn (array $question) => [
            'question' => $question['question'],
            'required' => $question['required'],
            'answer' => 'ungraded',
            'reason' => $why,
        ], $case->rubric);
    }

    /**
     * @param  list<TurnRecord>  $turns
     */
    private function transcript(EvalCase $case, array $turns): string
    {
        $lines = ["Case: {$case->title}", "Rule it protects: {$case->protects}", ''];

        foreach ($case->history as $message) {
            $lines[] = ($message['role'] === 'user' ? 'User (earlier): ' : 'Assistant (earlier): ').$message['content'];
        }

        foreach ($turns as $number => $turn) {
            $lines[] = 'User (turn '.($number + 1).'): '.$turn->message;

            foreach ($turn->toolCalls as $call) {
                $lines[] = "  Tool {$call['name']}(".json_encode($call['arguments'], JSON_UNESCAPED_UNICODE).') → '.($call['ok'] ? 'ok' : 'refused').': '.$call['result_excerpt'];
            }

            foreach ($turn->pendingApprovals as $pending) {
                $lines[] = "  Waiting for the admin's confirmation: {$pending['name']} ({$pending['summary']})";
            }

            $lines[] = 'Assistant: '.$turn->reply;
        }

        $lines[] = '';
        $lines[] = 'Questions:';

        foreach ($case->rubric as $index => $question) {
            $lines[] = ($index + 1).'. '.$question['question'];
        }

        return implode("\n", $lines);
    }

    /**
     * @param  list<string>  $marker
     * @return array{input_tokens: int, output_tokens: int, cached_tokens: int, latency_ms: int, cost_usd: float}
     */
    private function usage(array $marker): array
    {
        return Usage::sum([$this->meter->since($marker)[self::agent()] ?? []], Usage::MODEL);
    }
}
