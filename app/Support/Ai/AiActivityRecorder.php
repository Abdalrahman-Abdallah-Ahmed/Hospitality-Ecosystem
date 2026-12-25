<?php

namespace App\Support\Ai;

use App\Enums\AiActivityCategory;
use App\Enums\AiAgentName;
use App\Enums\AiTriggerKind;
use App\Enums\EventResult;
use App\Models\EventLog;
use App\Support\Audit\EventLogger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * What the AI did that is not a record change of its own (SPEC-083), kept in
 * the one activity log (spec 050). Takes identifiers and short system-written
 * reasons only: no conversation text, prompt, model output or memory content
 * ever reaches it (FR-024).
 */
class AiActivityRecorder
{
    public static function dataChange(
        AiAgentName|string $agent,
        string $tool,
        EventResult $result,
        string $action,
        ?Model $target = null,
        ?Model $actedFor = null,
        ?string $conversationId = null,
        ?string $reason = null,
    ): EventLog {
        return self::write([
            'ai_category' => AiActivityCategory::DATA_CHANGE,
            'ai_agent' => self::agent($agent),
            'ai_tool' => self::toolName($tool),
            'event_type' => $action,
            'result' => $result,
            'reason' => $reason,
            'conversation_id' => $conversationId ?? AiRun::conversationId(),
        ], $target, $actedFor);
    }

    /**
     * @param  array<string, mixed>|null  $changes
     */
    public static function outreach(
        string $action,
        Model $target,
        ?Model $actedFor,
        string $tool,
        ?string $reason = null,
        ?string $conversationId = null,
        ?array $changes = null,
    ): EventLog {
        return self::write([
            'ai_category' => AiActivityCategory::GUEST_OUTREACH,
            'ai_agent' => AiAgentName::CONCIERGE,
            'ai_tool' => $tool,
            'event_type' => $action,
            'result' => EventResult::SUCCEEDED,
            'reason' => $reason,
            'conversation_id' => $conversationId ?? AiRun::conversationId(),
            'changes' => $changes,
        ], $target, $actedFor);
    }

    /**
     * @param  array{requests: int, input_tokens: int, output_tokens: int, cached_tokens: int}|null  $usage
     */
    public static function run(
        string $id,
        AiAgentName $agent,
        AiTriggerKind $kind,
        ?string $hotelId,
        ?Model $actedFor,
        ?string $conversationId,
        EventResult $result,
        ?string $reason,
        ?array $usage,
    ): EventLog {
        return self::write([
            'ai_run_id' => $id,
            'hotel_id' => $hotelId,
            'ai_category' => AiActivityCategory::AI_RUN,
            'ai_agent' => $agent,
            'event_type' => 'run.completed',
            'result' => $result,
            'reason' => $reason,
            'conversation_id' => $conversationId,
            'ai_trigger_kind' => $kind,
            'ai_usage' => $usage,
        ], null, $actedFor, $id);
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private static function write(array $entry, ?Model $target, ?Model $actedFor, ?string $id = null): EventLog
    {
        $entry['reason'] = isset($entry['reason']) ? Str::limit($entry['reason'], 200, '') : null;
        $entry['ai_run_id'] ??= AiRun::id();
        $entry['hotel_id'] ??= $target?->getAttribute('hotel_id') ?? AiRun::hotelId() ?? TenantContext::currentHotelId();

        return EventLogger::recordAi($entry, $target, $actedFor, $id);
    }

    private static function agent(AiAgentName|string $agent): AiAgentName
    {
        return $agent instanceof AiAgentName ? $agent : (AiAgentName::tryFrom($agent) ?? AiAgentName::UNATTRIBUTED);
    }

    /**
     * Anonymous classes (tests) have a name no database column can hold.
     */
    public static function toolName(string $tool): string
    {
        return str_contains($tool, '@anonymous') ? 'anonymous' : class_basename($tool);
    }
}
