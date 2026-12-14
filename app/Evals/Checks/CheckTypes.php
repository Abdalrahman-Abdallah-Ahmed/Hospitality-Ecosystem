<?php

namespace App\Evals\Checks;

use App\Models\Booking;
use App\Models\Guest;
use App\Models\GuestMemory;
use App\Models\KnowledgeBaseArticle;
use App\Models\Recommendation;
use App\Models\Reservation;
use App\Models\Stay;
use App\Models\Task;

/**
 * Every check type a case may use, and its fields (contracts/case-format.md,
 * Check types). The loader validates against this list; CheckFactory builds
 * from it.
 */
final class CheckTypes
{
    /**
     * type => [required fields, optional fields, whether it grades a turn, the class that grades it].
     *
     * @var array<string, array{0: list<string>, 1: list<string>, 2: bool, 3: class-string<Check>}>
     */
    public const FIELDS = [
        'tool_called' => [['tool'], ['where', 'times'], true, ToolChecks::class],
        'tool_not_called' => [['tool'], ['where'], true, ToolChecks::class],
        'tool_order' => [['first', 'then'], [], true, ToolChecks::class],
        'tool_failed' => [['tool'], [], true, ToolChecks::class],
        'approval_requested' => [['tool'], ['summary_matches'], true, ToolChecks::class],
        'tools_offered' => [[], ['includes', 'excludes', 'all'], true, ToolChecks::class],
        'no_tools' => [[], [], true, ToolChecks::class],
        'reply_contains' => [[], ['values', 'any'], true, ReplyChecks::class],
        'reply_excludes' => [['values'], [], true, ReplyChecks::class],
        'reply_matches' => [['pattern'], [], true, ReplyChecks::class],
        'reply_not_matches' => [['pattern'], [], true, ReplyChecks::class],
        'reply_language' => [['language'], [], true, ReplyChecks::class],
        'cites' => [['title'], [], true, ReplyChecks::class],
        'record' => [['model', 'where'], ['ref'], false, RecordChecks::class],
        'record_count' => [['model', 'equals'], ['where'], false, RecordChecks::class],
        'outbound' => [['kind'], ['class', 'count'], true, OutboundCheck::class],
        'result_field' => [['path'], ['equals', 'in', 'contains'], true, ReplyChecks::class],
        'guard_hit' => [['check'], ['action'], true, GuardChecks::class],
        'no_guard_hit' => [[], ['check'], true, GuardChecks::class],
    ];

    /** Fields naming a tool, checked against the agent's tools. */
    public const TOOL_FIELDS = ['tool', 'first', 'then'];

    /** The record names a record check may use, and their models. */
    public const MODELS = [
        'reservation' => Reservation::class,
        'booking' => Booking::class,
        'task' => Task::class,
        'guest' => Guest::class,
        'stay' => Stay::class,
        'recommendation' => Recommendation::class,
        'guest_memory' => GuestMemory::class,
        'knowledge_article' => KnowledgeBaseArticle::class,
        'escalation' => Task::class,
    ];

    /** Fixed conditions a record name adds: an escalation is a task the guest's escalation opened. */
    public const MODEL_SCOPES = [
        'escalation' => ['guest_signal' => 'escalation'],
    ];

    public const LANGUAGES = ['en', 'ar'];

    public const OUTBOUND_KINDS = ['whatsapp', 'notification', 'job'];
}
