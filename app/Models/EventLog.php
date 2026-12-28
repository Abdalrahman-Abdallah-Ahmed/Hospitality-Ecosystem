<?php

namespace App\Models;

use App\Concerns\BelongsToHotel;
use App\Enums\ActorKind;
use App\Enums\AiActivityCategory;
use App\Enums\AiAgentName;
use App\Enums\AiTriggerKind;
use App\Enums\EventResult;
use App\Enums\EvidenceLevel;
use App\Models\Concerns\Filterable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use RuntimeException;

/**
 * One entry in the audit trail. Written only by App\Support\Audit\EventLogger
 * (via the RecordsEvents trait); append-only, so the model refuses updates and
 * deletes the same way the transaction ledger does.
 */
class EventLog extends Model
{
    use BelongsToHotel, Filterable, HasUuids;

    protected $table = 'event_log';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'hotel_id',
        'event_type',
        'subject_type',
        'subject_id',
        'actor_type',
        'actor_id',
        'actor_kind',
        'changes',
        'context',
        'evidence_level',
        'reason',
        'occurred_at',
        'subject_name',
        'actor_name',
        'result',
        'ai_category',
        'ai_agent',
        'ai_tool',
        'ai_run_id',
        'conversation_id',
        'ai_trigger_kind',
        'ai_usage',
        'is_platform',
        'hotel_group_id',
    ];

    protected $casts = [
        'changes' => 'array',
        'context' => 'array',
        'evidence_level' => EvidenceLevel::class,
        'actor_kind' => ActorKind::class,
        'occurred_at' => 'datetime',
        'result' => EventResult::class,
        'ai_category' => AiActivityCategory::class,
        'ai_agent' => AiAgentName::class,
        'ai_trigger_kind' => AiTriggerKind::class,
        'ai_usage' => 'array',
        'is_platform' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new RuntimeException('The event log is append-only; entries cannot be updated.');
        });

        static::deleting(function (): void {
            throw new RuntimeException('The event log is append-only; entries cannot be deleted.');
        });
    }

    /**
     * Whether hotel staff must not see the actor's contact details or IP: a
     * super admin (spec 027 FR-019c), or a user who no longer exists, who
     * can't be told apart from one.
     */
    public function actorIsPlatformOrGone(): bool
    {
        return $this->actor_type === (new User)->getMorphClass()
            && ($this->actor === null || $this->actor->isSuperAdmin());
    }

    /** The account a platform event concerned at the time (spec 054). */
    public function account(): BelongsTo
    {
        return $this->belongsTo(HotelGroup::class, 'hotel_group_id')->withTrashed();
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    public function actor(): MorphTo
    {
        return $this->morphTo();
    }
}
