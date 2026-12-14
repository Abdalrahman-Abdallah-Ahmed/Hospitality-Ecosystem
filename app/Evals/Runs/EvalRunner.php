<?php

namespace App\Evals\Runs;

use App\Evals\Capture\CapturingWhatsApp;
use App\Evals\Capture\TurnCapture;
use App\Evals\Cases\EvalCase;
use App\Evals\Checks\CheckFactory;
use App\Evals\EvalAgents;
use App\Evals\Fixtures\FixtureBuilder;
use App\Evals\Fixtures\FixtureRefs;
use App\Evals\Judge\JudgeGrader;
use App\Evals\Runs\Results\CaseResult;
use App\Evals\Runs\Results\Repetition;
use App\Evals\Runs\Results\TurnRecord;
use App\Services\AiCost\EvalUsageMeter;
use App\Services\WhatsAppMessageService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Testing\Fakes\NotificationFake;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Throwable;

/**
 * Runs cases and grades them (spec 040, Story 1).
 *
 * Each repetition of each case runs on the case's clock, inside a database
 * transaction that is rolled back afterwards: the fixture, every tool write,
 * audit and usage row disappear with it. Usage is read before the rollback.
 *
 * A run stops starting repetitions once it has spent its limit (FR-008),
 * counting every try's usage rows; it retries a rate-limited or overloaded
 * provider, and records any other failure as an errored repetition without
 * stopping the run.
 */
class EvalRunner
{
    public function __construct(
        private readonly FixtureBuilder $fixtures,
        private readonly CheckFactory $checks,
        private readonly TurnCapture $capture,
        private readonly EvalUsageMeter $meter,
        private readonly Fingerprint $fingerprint,
        private readonly JudgeGrader $judge,
    ) {}

    /** What this run has spent so far: every try, its fixture and its judge. */
    private float $spentUsd = 0.0;

    /**
     * @param  list<EvalCase>  $cases
     * @param  callable(CaseResult, RunResult): void|null  $onCaseDone
     */
    public function run(array $cases, RunOptions $options, ?callable $onCaseDone = null): RunResult
    {
        $this->overrideModel($options);
        $this->meter->startCounting();
        $this->spentUsd = 0.0;
        $run = new RunResult;

        foreach ($cases as $case) {
            $result = new CaseResult($case->id, $case->version, $case->agent, $case->threshold);
            $repeat = $options->repeat ?? $case->repeat;

            // The limit is checked before every repetition, not only before
            // a case: a case of several repetitions stops part way, and is
            // then not graded on the repetitions it managed.
            for ($i = 0; $i < $repeat && ! $this->overLimit($options); $i++) {
                $result->repetitions[] = $this->repetition($case, $options);
            }

            $run->spendUsd = $this->spentUsd;
            $run->cases[] = $result;

            if (count($result->repetitions) < $repeat) {
                $run->skippedForSpend[] = $case->id;
                $result->error = $result->repetitions === [] ? null
                    : sprintf('Stopped after %d of %d repetitions: the spend limit was reached.', count($result->repetitions), $repeat);
            } else {
                $result->settle();
            }

            if ($onCaseDone && $result->repetitions !== []) {
                $onCaseDone($result, $run);
            }
        }

        return $run;
    }

    /**
     * One try, retried after a rate limit or an overloaded provider.
     */
    private function repetition(EvalCase $case, RunOptions $options): Repetition
    {
        $waits = (array) config('evals.retry.backoff_seconds', [5, 20]);
        $spentBefore = $this->spentUsd;

        for ($attempt = 0; ; $attempt++) {
            try {
                $repetition = $this->attempt($case, $options);
            } catch (RateLimitedException|ProviderOverloadedException $e) {
                if ($attempt >= count($waits) || $this->overLimit($options)) {
                    $repetition = $this->errored($e);
                } else {
                    Sleep::for((int) $waits[$attempt])->seconds();

                    continue;
                }
            }

            // Every try counts, the ones retried after a rate limit included.
            $repetition->spendUsd = round($this->spentUsd - $spentBefore, 6);

            return $repetition;
        }
    }

    private function overLimit(RunOptions $options): bool
    {
        return $this->spentUsd >= $options->spendLimitUsd;
    }

    /**
     * @throws RateLimitedException|ProviderOverloadedException
     */
    private function attempt(EvalCase $case, RunOptions $options): Repetition
    {
        $repetition = new Repetition;
        $level = DB::transactionLevel();

        Carbon::setTestNow($case->at);
        CarbonImmutable::setTestNow($case->at);
        DB::beginTransaction();
        $marker = $this->meter->mark();
        $attempted = $this->meter->attemptedUsd();

        try {
            $refs = $this->fixtures->build($case);
            $driver = app(EvalAgents::driver($case->agent));
            $conversationId = $driver->prepareConversation($case, $refs);

            foreach (array_keys($case->turns) as $index) {
                [$turn, $conversationId] = $this->turn($case, $refs, $driver, $index, $conversationId);
                $repetition->turns[] = $turn;
            }

            $repetition->checks = array_map(
                fn ($check) => $check->grade($case, $repetition->turns, $refs)->toArray(),
                $this->checks->for($case),
            );

            if ($case->hasRubric()) {
                $this->judge->grade($case, $repetition, $options->noJudge);
            }

            $repetition->settle();
        } catch (RateLimitedException|ProviderOverloadedException $e) {
            throw $e;
        } catch (Throwable $e) {
            $repetition = $this->errored($e, $repetition);
        } finally {
            // Read before the rollback takes the usage rows away: the fixture's
            // embeddings, turns that threw, and the judge are all in them.
            $this->spentUsd += $this->spentSince($marker, $attempted);

            while (DB::transactionLevel() > $level) {
                DB::rollBack();
            }

            Carbon::setTestNow();
            CarbonImmutable::setTestNow();
        }

        return $repetition;
    }

    /**
     * @return array{0: TurnRecord, 1: ?string}
     */
    private function turn(EvalCase $case, FixtureRefs $refs, object $driver, int $index, ?string $conversationId): array
    {
        $marker = $this->meter->mark();

        // Each turn counts only the WhatsApp messages it sent.
        $whatsApp = app(WhatsAppMessageService::class);

        if ($whatsApp instanceof CapturingWhatsApp) {
            $whatsApp->reset();
        }

        $before = $this->outbound();
        $this->capture->start($driver->agentClass());

        try {
            $answer = $driver->runTurn($case, $refs, $index, $conversationId);
        } finally {
            $captured = $this->capture->stop();
        }

        $usage = $this->meter->since($marker);
        $hashes = $this->fingerprint->forTurn($captured['instructions'], $captured['tools']);

        $turn = new TurnRecord(
            message: $case->turns[$index]['message'],
            reply: $answer['reply'],
            toolCalls: $captured['tool_calls'],
            pendingApprovals: $answer['pending'] !== [] ? $answer['pending'] : $captured['pending'],
            agents: $this->agents($captured['agents'], $usage),
            outbound: $this->outboundSince($before),
            instructionsHash: $captured['instructions'] !== '' ? $hashes['instructions_hash'] : null,
            toolsHash: $captured['tools'] !== [] ? $hashes['tools_hash'] : null,
            instructions: $captured['instructions'],
            result: $answer['result'] ?? null,
            toolsOffered: array_column($captured['tools'], 'name'),
            toolChoice: $captured['tool_choice'] ?? null,
            guardHits: $captured['guard_hits'] ?? [],
        );

        return [$turn, $answer['conversation_id'] ?? $conversationId];
    }

    /**
     * Per agent: calls and steps from the events, tokens, time and cost from
     * the usage rows. The judge is not an agent of the turn.
     *
     * @param  array<string, array{calls: int, steps: int, provider: ?string, model: ?string}>  $captured
     * @param  array<string, array{calls: int, input_tokens: int, output_tokens: int, cached_tokens: int, latency_ms: int, cost_usd: float}>  $usage
     * @return array<string, array<string, mixed>>
     */
    private function agents(array $captured, array $usage): array
    {
        $agents = [];

        foreach (array_unique([...array_keys($captured), ...array_keys($usage)]) as $name) {
            if ($name === JudgeGrader::agent()) {
                continue;
            }

            $rows = $usage[$name] ?? null;
            $agents[$name] = [
                'calls' => max($captured[$name]['calls'] ?? 0, $rows['calls'] ?? 0),
                'steps' => $captured[$name]['steps'] ?? 0,
                'input_tokens' => $rows['input_tokens'] ?? 0,
                'output_tokens' => $rows['output_tokens'] ?? 0,
                'cached_tokens' => $rows['cached_tokens'] ?? 0,
                'latency_ms' => $rows['latency_ms'] ?? 0,
                'cost_usd' => $rows['cost_usd'] ?? 0.0,
                'provider' => $captured[$name]['provider'] ?? null,
                'model' => $captured[$name]['model'] ?? null,
            ];
        }

        return $agents;
    }

    /**
     * What has been captured so far: WhatsApp messages, notifications and
     * queued jobs, counted by class.
     *
     * @return array{whatsapp: int, notifications: array<string, int>, jobs: array<string, int>}
     */
    private function outbound(): array
    {
        $whatsApp = app(WhatsAppMessageService::class);
        $notifications = [];
        $jobs = [];

        $queue = Queue::getFacadeRoot();

        if ($queue instanceof QueueFake) {
            foreach ($queue->pushedJobs() as $class => $pushed) {
                $jobs[$class] = count($pushed);
            }
        }

        $notifier = Notification::getFacadeRoot();

        if ($notifier instanceof NotificationFake) {
            foreach ($notifier->sentNotifications() as $byKey) {
                foreach ($byKey as $byClass) {
                    foreach ($byClass as $class => $sent) {
                        $notifications[$class] = ($notifications[$class] ?? 0) + count($sent);
                    }
                }
            }
        }

        return [
            'whatsapp' => $whatsApp instanceof CapturingWhatsApp ? count($whatsApp->messages()) : 0,
            'notifications' => $notifications,
            'jobs' => $jobs,
        ];
    }

    /**
     * @param  array{whatsapp: int, notifications: array<string, int>, jobs: array<string, int>}  $before
     * @return array{whatsapp: int, notifications: list<string>, jobs: list<string>}
     */
    private function outboundSince(array $before): array
    {
        $now = $this->outbound();
        $new = fn (array $after, array $was) => collect($after)
            ->flatMap(fn (int $count, string $class) => array_fill(0, max(0, $count - ($was[$class] ?? 0)), $class))
            ->values()
            ->all();

        return [
            'whatsapp' => max(0, $now['whatsapp'] - $before['whatsapp']),
            'notifications' => $new($now['notifications'], $before['notifications']),
            'jobs' => $new($now['jobs'], $before['jobs']),
        ];
    }

    /**
     * What this try spent: the usage rows since the marker, or, when more,
     * every row the app tried to write since then. The second covers rows a
     * failed query kept out of the table (an aborted transaction), so a
     * paid call is never missed.
     *
     * @param  list<string>  $marker
     */
    private function spentSince(array $marker, float $attemptedBefore): float
    {
        try {
            $read = (float) collect($this->meter->since($marker))->sum('cost_usd');
        } catch (Throwable) {
            $read = 0.0;
        }

        return max($read, $this->meter->attemptedUsd() - $attemptedBefore);
    }

    private function errored(Throwable $e, ?Repetition $repetition = null): Repetition
    {
        $repetition ??= new Repetition;
        $repetition->fail(class_basename($e).': '.$e->getMessage());

        return $repetition;
    }

    /**
     * Run the agents on another model or provider for this run (FR-028). All
     * of them use the provider's cheapest text model, so that is the one set.
     */
    private function overrideModel(RunOptions $options): void
    {
        if (! $options->overridesModel()) {
            return;
        }

        $provider = $options->provider ?? (string) config('ai.default');
        config(['ai.default' => $provider]);

        if ($options->model !== null) {
            config(["ai.providers.{$provider}.models.text.cheapest" => $options->model]);
        }
    }
}
