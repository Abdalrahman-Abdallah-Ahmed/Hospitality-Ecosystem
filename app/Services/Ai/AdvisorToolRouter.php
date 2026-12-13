<?php

namespace App\Services\Ai;

use App\Ai\Agents\AdvisorToolRouterAgent;
use App\Ai\Tools\Admin\AdminToolset;
use App\Ai\Tools\Admin\ToolChoice;
use App\Ai\Tools\Admin\ToolChoiceReason;
use App\Ai\Tools\Admin\ToolGroup;
use App\Events\AdvisorToolsChosen;
use App\Exceptions\AiRefusedException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Decides which tool groups one Advisor turn is given (spec 041,
 * contracts/advisor-tool-groups.md).
 *
 * The classifier's answer is treated like any other model output: checked
 * before anything trusts it. Whenever it fails, is malformed or says it is
 * unsure, the turn gets every tool, as before this spec. Grouping only
 * filters the list AdminToolset builds: every tool keeps its guard,
 * permission check and confirmation.
 */
class AdvisorToolRouter
{
    /** How many earlier messages the classifier reads, for follow-ups. */
    public const HISTORY_MESSAGES = 6;

    /**
     * @param  array{tools: array<string, string>}|null  $pause  the actions waiting for this admin's confirmation
     * @param  bool  $answersPause  the turn is the admin's answer to them (yes or no), not a new request
     * @param  bool  $hasImage  the message comes with an image
     */
    public function choose(?string $conversationId, string $message, ?array $pause, bool $answersPause, bool $hasImage = false): ToolChoice
    {
        $choice = $this->decide($conversationId, $message, $pause, $answersPause, $hasImage);

        AdvisorToolsChosen::dispatch($choice);

        return $choice;
    }

    /**
     * @param  array{tools: array<string, string>}|null  $pause
     */
    private function decide(?string $conversationId, string $message, ?array $pause, bool $answersPause, bool $hasImage): ToolChoice
    {
        // The framework reruns the paused calls, so their tools must be there.
        // The pause is the previous turn, so its tools are also its groups.
        if ($answersPause && $pause !== null) {
            return ToolChoice::groups($this->groupsOf(array_values($pause['tools'])), ToolChoiceReason::CONFIRMATION);
        }

        $sticky = $this->previousTurnGroups($conversationId);

        if ($hasImage && trim($message) === '') {
            return ToolChoice::groups([...$sticky, ToolGroup::RESERVATIONS_STAYS], ToolChoiceReason::IMAGE);
        }

        try {
            $output = AdvisorToolRouterAgent::make()->prompt($this->promptFor($conversationId, $message))->structured;
        } catch (AiRefusedException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            return ToolChoice::all(self::isTimeout($e) ? ToolChoiceReason::FALLBACK_TIMEOUT : ToolChoiceReason::FALLBACK_ERROR);
        }

        $named = $output['groups'] ?? null;
        $groups = $this->validGroups($named);

        if ($groups === null || ! in_array($output['confidence'] ?? null, ['high', 'low'], true)) {
            return ToolChoice::all(ToolChoiceReason::FALLBACK_INVALID, is_array($named) ? array_map('strval', array_filter($named, 'is_scalar')) : null);
        }

        $classifierGroups = array_map(fn (ToolGroup $group) => $group->value, $groups);

        if ($output['confidence'] === 'low') {
            return ToolChoice::all(ToolChoiceReason::FALLBACK_LOW_CONFIDENCE, $classifierGroups);
        }

        // No group: a greeting, a policy question, or something the advisor
        // must refuse. Given only the core tools, the model read its rules out
        // word for word (spec 041 evaluation, 2026-12-13), so these turns get
        // every tool, as before tool groups.
        if ($groups === []) {
            return ToolChoice::all(ToolChoiceReason::NO_GROUP, $classifierGroups);
        }

        return ToolChoice::groups(
            [...$groups, ...$sticky, ...($hasImage ? [ToolGroup::RESERVATIONS_STAYS] : [])],
            ToolChoiceReason::CLASSIFIED,
            $classifierGroups,
        );
    }

    /**
     * The groups the classifier named, or null when its answer is not a
     * list of groups it may name.
     *
     * @return list<ToolGroup>|null
     */
    private function validGroups(mixed $named): ?array
    {
        if (! is_array($named) || ! array_is_list($named)) {
            return null;
        }

        $groups = [];

        foreach ($named as $value) {
            $group = is_string($value) ? ToolGroup::tryFrom($value) : null;

            if ($group === null || $group === ToolGroup::CORE) {
                return null;
            }

            $groups[] = $group;
        }

        return $groups;
    }

    private function promptFor(?string $conversationId, string $message): string
    {
        $history = $conversationId === null ? collect() : $this->messages($conversationId)
            ->whereIn('role', ['user', 'assistant'])
            ->where('content', '!=', '')
            ->orderByDesc('id')
            ->limit(self::HISTORY_MESSAGES)
            ->get(['role', 'content'])
            ->reverse();

        $earlier = $history->map(fn ($row) => ($row->role === 'user' ? 'Admin: ' : 'Assistant: ').$row->content)->implode("\n");

        return "Earlier messages:\n".($earlier ?: '(none)')."\n\nAdmin message:\n{$message}";
    }

    /**
     * The groups of every tool the advisor called on its previous turn, so a
     * follow-up ("and room 305?") keeps the tools it was just using.
     *
     * @return list<ToolGroup>
     */
    private function previousTurnGroups(?string $conversationId): array
    {
        if ($conversationId === null) {
            return [];
        }

        $calls = $this->messages($conversationId)
            ->where('role', 'assistant')
            ->orderByDesc('id')
            ->value('tool_calls');

        $names = collect(json_decode((string) $calls, true) ?: [])->pluck('name')->filter()->all();

        return $this->groupsOf($names);
    }

    /**
     * @param  list<string>  $toolNames
     * @return list<ToolGroup>
     */
    private function groupsOf(array $toolNames): array
    {
        $byTool = AdminToolset::groupsByTool();

        return collect($toolNames)->flatMap(fn (string $name) => $byTool[$name] ?? [])->values()->all();
    }

    private function messages(string $conversationId): Builder
    {
        return DB::table(config('ai.conversations.tables.messages', 'agent_conversation_messages'))
            ->where('conversation_id', $conversationId);
    }

    private static function isTimeout(Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof ConnectionException || preg_match('/timed out|timeout|cURL error 28/i', $cause->getMessage())) {
                return true;
            }
        }

        return false;
    }
}
