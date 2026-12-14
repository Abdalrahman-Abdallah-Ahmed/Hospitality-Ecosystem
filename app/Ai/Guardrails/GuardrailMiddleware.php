<?php

namespace App\Ai\Guardrails;

use App\Ai\Agents\ReplyRepairAgent;
use App\Events\GuardrailHit;
use App\Support\Ai\LanguageDetector;
use App\Support\Ai\ToolOutcome;
use Closure;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\ToolResult;
use Throwable;
use WeakMap;

/**
 * The guard around every Guest Concierge and Admin Advisor turn (spec 042,
 * contracts/guard-pipeline.md), as laravel/ai agent middleware.
 *
 * It runs inside the library's RememberConversation (research R1): the
 * conversation stores the user's own words, and the reply this middleware
 * settles on is the one stored, logged and sent. No caller is changed.
 *
 * Before the model, the message is screened; text shaped like instructions
 * is framed as the user's words, and a clear attempt also turns on a
 * one-turn reminder. After the model, the reply passes every check of the
 * agent's profile with no extra call, or gets one repair with no tools, and
 * then the fixed safe reply. Every hit is recorded on the turn's AI run, with
 * no text. A check that throws lets the turn through and is reported, except
 * the instruction leak check, which sends the safe reply instead.
 */
final class GuardrailMiddleware
{
    /** How much of each tool result the repair is shown. */
    private const RESULT_EXCERPT = 800;

    private const UUID = '/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i';

    /**
     * The message each agent's hit was last recorded for. The middleware runs
     * once per provider attempt (withModelFailover), so a turn that fails
     * over is screened again: its hit is recorded once.
     *
     * @var WeakMap<Agent, string>|null
     */
    private static ?WeakMap $recorded = null;

    public function handle(AgentPrompt $prompt, Closure $next): mixed
    {
        $agent = $prompt->agent;

        if (! $agent instanceof GuardedAgent) {
            return $next($prompt);
        }

        $profile = $agent->guardProfile();
        $message = $prompt->prompt;

        if (! $prompt->hasApprovalDecisions() && trim($message) !== '') {
            $prompt = $this->screen($prompt, $agent, $profile);
        }

        $response = $next($prompt);

        if ($response instanceof AgentResponse
            && $profile->outputChecks !== []
            && ! $response->hasPendingApprovals()
            && trim($response->text) !== '') {
            $this->guardReply($agent, $profile, $message, $prompt, $response);
        }

        return $response;
    }

    /**
     * Rules 1–4: frame instruction-shaped text, remind the agent on a hit.
     *
     * @param  Agent&GuardedAgent  $agent
     */
    private function screen(AgentPrompt $prompt, Agent $agent, GuardProfile $profile): AgentPrompt
    {
        try {
            $verdict = InjectionScreen::screen($prompt->prompt);
        } catch (Throwable $e) {
            report($e);

            if ($this->firstAttempt($agent, $prompt->prompt)) {
                GuardrailHit::dispatch(GuardCheck::INJECTION, GuardAction::ALLOWED, true);
            }

            return $prompt;
        }

        if ($verdict->isHit()) {
            $agent->flagScreenedMessage();

            if ($this->firstAttempt($agent, $prompt->prompt)) {
                GuardrailHit::dispatch(GuardCheck::INJECTION, GuardAction::ANNOTATED);
            }
        }

        return $verdict->needsFrame()
            ? $prompt->revise(MessageFrame::wrap($prompt->prompt, $profile->messageTag()))
            : $prompt;
    }

    /**
     * Whether this is the first time this agent screens this message, so its
     * hit is recorded once however many providers the turn tries.
     */
    private function firstAttempt(Agent $agent, string $message): bool
    {
        self::$recorded ??= new WeakMap;

        if ((self::$recorded[$agent] ?? null) === $message) {
            return false;
        }

        self::$recorded[$agent] = $message;

        return true;
    }

    /**
     * Rules 5–9: check the reply, repair it once, or replace it.
     *
     * @param  Agent&GuardedAgent  $agent
     */
    private function guardReply(Agent $agent, GuardProfile $profile, string $message, AgentPrompt $prompt, AgentResponse $response): void
    {
        try {
            $evidence = TurnEvidence::for($agent, $profile, $message, $response);
        } catch (Throwable $e) {
            // Nothing can be checked, so every check failed; one that fails
            // closed sends the safe reply.
            report($e);
            $this->finish($agent, $profile, $message, $response, [], $profile->outputChecks, $response->text, false);

            return;
        }

        [$problems, $failed] = $this->inspect($response->text, $evidence, $profile);

        if ($problems === [] || $this->closedFailure($failed)) {
            $this->finish($agent, $profile, $message, $response, $problems, $failed, $problems === [] ? $response->text : null, false);

            return;
        }

        $repaired = $this->repair($prompt, $response, $evidence, $problems);

        if ($repaired !== null) {
            [$again, $failedAgain] = $this->inspect($repaired, $evidence, $profile);
            $failed = [...$failed, ...$failedAgain];
            $problems = [...$problems, ...$again];
            $repaired = $again === [] ? $repaired : null;
        }

        $this->finish($agent, $profile, $message, $response, $problems, $failed, $repaired, true);
    }

    /**
     * Run the profile's checks on a reply.
     *
     * @return array{0: list<GuardCheck>, 1: list<GuardCheck>} the problems found, and the checks that threw
     */
    private function inspect(string $reply, TurnEvidence $evidence, GuardProfile $profile): array
    {
        $problems = [];
        $failed = [];

        foreach ($profile->outputChecks as $check) {
            try {
                if (app($check->guard())->fails($reply, $evidence)) {
                    $problems[] = $check;
                }
            } catch (Throwable $e) {
                report($e);
                $failed[] = $check;
            }
        }

        return [$problems, $failed];
    }

    /**
     * One more step with no tools, told what was wrong (never the reply's
     * own words). Null when it fails, times out or says nothing.
     *
     * @param  list<GuardCheck>  $problems
     */
    private function repair(AgentPrompt $prompt, AgentResponse $response, TurnEvidence $evidence, array $problems): ?string
    {
        try {
            $text = ReplyRepairAgent::make(instructions: $evidence->instructions, history: $evidence->history)
                ->prompt(
                    $this->repairNote($prompt->prompt, $response, $evidence, $problems),
                    timeout: (int) config('ai.guardrails.repair_timeout', 15),
                )->text;
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        return trim((string) $text) === '' ? null : (string) $text;
    }

    /**
     * @param  list<GuardCheck>  $problems
     */
    private function repairNote(string $message, AgentResponse $response, TurnEvidence $evidence, array $problems): string
    {
        // No tool names or record ids: the repair must not show them, so it is
        // not shown them.
        $results = $response->toolResults
            ->map(fn (ToolResult $result) => '- '.Str::limit(preg_replace(self::UUID, '[id]', ToolOutcome::text($result->result)), self::RESULT_EXCERPT))
            ->implode("\n");
        $language = match ($evidence->replyLanguages[0] ?? null) {
            'ar' => ' Reply in Arabic.',
            'en' => ' Reply in English.',
            default => '',
        };

        return trim($message."\n\n"
            ."[A note from the system, not from the {$evidence->speaker}: your previous reply to this message was not sent because it "
            .implode('; ', array_map(fn (GuardCheck $check) => $check->describe(), array_unique($problems, SORT_REGULAR)))
            .'. Write the reply again, using only this conversation and the results of the tools you called this turn'
            .($results !== '' ? ":\n{$results}\n" : ' (none). ')
            .'You cannot call tools now: if something was not done, say so plainly. '
            ."Do not repeat ids, field names or status codes from these results.{$language}]");
    }

    /**
     * Record what the guards did and set the final text: the given reply,
     * or the safe reply when there is none or a check failed closed.
     *
     * @param  Agent&GuardedAgent  $agent
     * @param  list<GuardCheck>  $problems
     * @param  list<GuardCheck>  $failed
     * @param  string|null  $reply  the reply to send; null for the safe reply
     * @param  bool  $repaired  whether $reply is a repair
     */
    private function finish(Agent $agent, GuardProfile $profile, string $message, AgentResponse $response, array $problems, array $failed, ?string $reply, bool $repaired): void
    {
        $failed = array_unique($failed, SORT_REGULAR);
        $replaced = $reply === null || $this->closedFailure($failed);

        foreach ($failed as $check) {
            GuardrailHit::dispatch($check, $check->failsClosed() ? GuardAction::REPLACED : GuardAction::ALLOWED, true);
        }

        foreach (array_unique($problems, SORT_REGULAR) as $check) {
            if ($replaced || $repaired) {
                GuardrailHit::dispatch($check, $replaced ? GuardAction::REPLACED : GuardAction::RETRIED);
            }
        }

        if ($replaced || $repaired) {
            try {
                $agent->discardReply();
            } catch (Throwable $e) {
                report($e);
            }
        }

        $response->text = $replaced ? $this->safeReply($agent, $profile, $message) : $reply;
    }

    /**
     * The fixed safe reply, in the person's language; for the Concierge,
     * after handing the conversation to staff (FR-013).
     *
     * @param  Agent&GuardedAgent  $agent
     */
    private function safeReply(Agent $agent, GuardProfile $profile, string $message): string
    {
        try {
            $handedOver = $agent->handOver();
        } catch (Throwable $e) {
            report($e);
            $handedOver = false;
        }

        try {
            $locale = $agent->replyLanguages($message)[0] ?? LanguageDetector::detect($message) ?? 'en';
        } catch (Throwable $e) {
            report($e);
            $locale = 'en';
        }

        return __($handedOver ? 'guardrails.safe_reply.handover' : $profile->fallbackReply, [], $locale);
    }

    /**
     * @param  list<GuardCheck>  $failed
     */
    private function closedFailure(array $failed): bool
    {
        return array_filter($failed, fn (GuardCheck $check) => $check->failsClosed()) !== [];
    }
}
