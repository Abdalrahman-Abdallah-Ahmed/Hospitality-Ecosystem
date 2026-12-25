<?php

use App\Models\EventLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * Spec 050, research R13: the old AI entries are carried into the log once.
 */

uses(RefreshDatabase::class);

function mamMigration(): object
{
    return require database_path('migrations/2026_12_26_000002_move_ai_activities_to_event_log.php');
}

/**
 * @param  array<string, mixed>  $attributes
 */
function mamOldRow(string $hotelId, array $attributes = []): string
{
    $id = (string) Str::uuid7();

    DB::table('ai_activities')->insert([
        'id' => $id,
        'hotel_id' => $hotelId,
        'category' => 'data_change',
        'agent' => 'concierge',
        'tool' => 'CreateBookingTool',
        'action' => 'booking.created',
        'result' => 'succeeded',
        'occurred_at' => '2026-06-15 12:00:00',
        'created_at' => '2026-06-15 12:00:00',
        ...$attributes,
    ]);

    return $id;
}

/**
 * The audit row an AI write already had, as it was stored before this spec.
 */
function mamAuditRow(string $hotelId, string $subjectId, ?string $runId, string $at = '2026-06-15 12:00:00'): string
{
    $id = (string) Str::uuid7();

    DB::table('event_log')->insert([
        'id' => $id,
        'hotel_id' => $hotelId,
        'event_type' => 'booking.created',
        'subject_type' => 'App\\Models\\Booking',
        'subject_id' => $subjectId,
        'actor_kind' => 'ai_agent',
        'context' => json_encode(['ai' => array_filter(['agent' => 'concierge', 'tool' => 'CreateBookingTool', 'run_id' => $runId])]),
        'occurred_at' => $at,
    ]);

    return $id;
}

it('carries over only the entries the log did not already have', function () {
    $hotel = cmaHotel();
    $admin = cmaAdmin($hotel);
    mamMigration()->down();
    $run = (string) Str::uuid7();

    // Matched by run, and matched by time with no run: not copied.
    [$withRun, $noRun, $late] = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];
    $stamped = mamAuditRow($hotel->id, $withRun, $run);
    mamOldRow($hotel->id, ['ai_run_id' => $run, 'target_type' => 'App\\Models\\Booking', 'target_id' => $withRun]);
    mamAuditRow($hotel->id, $noRun, null, '2026-06-15 12:00:04');
    mamOldRow($hotel->id, ['target_type' => 'App\\Models\\Booking', 'target_id' => $noRun]);

    // Six seconds apart: not the same change.
    mamAuditRow($hotel->id, $late, null, '2026-06-15 12:00:06');
    $copied = [
        mamOldRow($hotel->id, ['target_type' => 'App\\Models\\Booking', 'target_id' => $late]),
        mamOldRow($hotel->id, ['category' => 'ai_run', 'ai_run_id' => $run, 'tool' => null, 'action' => 'run.completed', 'conversation_id' => 'conv-late', 'trigger_kind' => 'guest_message', 'usage' => json_encode(['requests' => 2]), 'acted_for_type' => 'App\\Models\\User', 'acted_for_id' => $admin->id]),
        mamOldRow($hotel->id, ['result' => 'refused', 'action' => 'refused', 'reason' => 'permission']),
        mamOldRow($hotel->id, ['category' => 'guest_outreach', 'action' => 'proactive.sent']),
    ];

    mamMigration()->up();

    $rows = EventLog::withoutGlobalScope('hotel')->whereNotNull('ai_category')->where('hotel_id', $hotel->id)->get()->keyBy('id');

    expect(Schema::hasTable('ai_activities'))->toBeFalse()
        ->and($rows)->toHaveCount(7)
        ->and($rows->keys()->all())->toContain(...$copied)
        ->and($rows[$stamped]->ai_agent->value)->toBe('concierge')
        ->and($rows[$stamped]->ai_tool)->toBe('CreateBookingTool')
        ->and($rows[$stamped]->ai_run_id)->toBe($run)
        ->and($rows[$stamped]->conversation_id)->toBe('conv-late')
        ->and($rows[$copied[1]]->actor_id)->toBe($admin->id)
        ->and($rows[$copied[1]]->actor_name)->toBe($admin->name)
        ->and($rows[$copied[1]]->ai_usage)->toBe(['requests' => 2])
        ->and($rows[$copied[1]]->ai_trigger_kind->value)->toBe('guest_message')
        ->and($rows[$copied[2]]->result->value)->toBe('refused');
});
