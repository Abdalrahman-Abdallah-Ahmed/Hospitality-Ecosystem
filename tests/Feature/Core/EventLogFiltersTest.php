<?php

use App\Enums\ActorKind;
use App\Enums\UserRole;
use App\Models\EventLog;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\Task;
use App\Models\User;
use App\Support\Audit\EventLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

/*
 * Spec 050, story 2: filters that combine, with choices from the backend.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function elfRow(Hotel $hotel, array $attributes = []): string
{
    return EventLog::create([
        'hotel_id' => $hotel->id,
        'event_type' => 'task.updated',
        'subject_type' => (new Task)->getMorphClass(),
        'subject_id' => (string) Str::uuid7(),
        'actor_kind' => ActorKind::SYSTEM->value,
        'occurred_at' => '2026-06-15 12:00:00',
        ...$attributes,
    ])->id;
}

function elfIds($test, User $admin, string $query): array
{
    return array_column(cmaRequest($test, $admin, 'GET', '/api/event-log?per_page=100&'.$query)->assertOk()->json('body.data'), 'id');
}

/**
 * A hotel with a staff change, an AI change and a guest outreach entry.
 */
function elfMixed(): array
{
    $hotel = cmaHotel();
    $admin = cmaAdmin($hotel);
    EventLog::withoutGlobalScope('hotel')->getQuery()->where('hotel_id', $hotel->id)->delete();

    $guestId = (string) Str::uuid7();
    $record = (string) Str::uuid7();
    $run = (string) Str::uuid7();

    $staff = elfRow($hotel, ['actor_type' => $admin->getMorphClass(), 'actor_id' => $admin->id, 'actor_kind' => 'user', 'actor_name' => 'Maha', 'subject_id' => $record]);
    $ai = elfRow($hotel, [
        'event_type' => 'booking.created', 'subject_type' => 'App\\Models\\Booking', 'actor_kind' => 'ai_agent', 'actor_type' => (new Guest)->getMorphClass(), 'actor_id' => $guestId,
        'ai_category' => 'data_change', 'ai_agent' => 'concierge', 'ai_tool' => 'CreateBookingTool', 'ai_run_id' => $run, 'conversation_id' => 'conv-9',
    ]);
    $refused = elfRow($hotel, [
        'event_type' => 'refused', 'subject_type' => null, 'subject_id' => null, 'actor_kind' => 'ai_agent', 'result' => 'refused',
        'ai_category' => 'guest_outreach', 'ai_agent' => 'admin_advisor',
    ]);

    return compact('hotel', 'admin', 'guestId', 'record', 'run', 'staff', 'ai', 'refused');
}

it('filters by each field', function (Closure $query, array $expected) {
    $seed = elfMixed();

    expect(elfIds($this, $seed['admin'], $query($seed)))->toEqualCanonicalizing(array_map(fn (string $key) => $seed[$key], $expected));
})->with([
    'staff person' => [fn (array $s) => "actor_id={$s['admin']->id}", ['staff']],
    'guest the AI acted for' => [fn (array $s) => "actor_id={$s['guestId']}", ['ai']],
    'one kind' => [fn () => 'actor_kind=ai_agent', ['ai', 'refused']],
    'several kinds' => [fn () => 'actor_kind=user,ai_agent', ['staff', 'ai', 'refused']],
    'actions' => [fn () => 'event_type=booking.created,refused', ['ai', 'refused']],
    'record type' => [fn () => 'subject_type=booking', ['ai']],
    'one record' => [fn (array $s) => "subject_type=task&subject_id={$s['record']}", ['staff']],
    'result' => [fn () => 'result=refused', ['refused']],
    'category' => [fn () => 'ai_category=data_change,guest_outreach', ['ai', 'refused']],
    'agent' => [fn () => 'ai_agent=concierge', ['ai']],
    'tool' => [fn () => 'ai_tool=CreateBookingTool', ['ai']],
    'run' => [fn (array $s) => "ai_run_id={$s['run']}", ['ai']],
    'conversation' => [fn () => 'conversation_id=conv-9', ['ai']],
    'combined' => [fn () => 'actor_kind=ai_agent&result=succeeded', ['ai']],
    'nothing matches' => [fn () => 'actor_kind=import', []],
    'unknown record' => [fn () => 'subject_type=task&subject_id='.Str::uuid7(), []],
]);

it('includes both end dates in the hotel\'s own time', function () {
    $hotel = cmaHotel('Asia/Riyadh');
    $admin = cmaAdmin($hotel);
    // Riyadh is three hours ahead: 1 June starts at 21:00 UTC on 31 May.
    $before = elfRow($hotel, ['occurred_at' => '2026-05-31 20:59:59']);
    $first = elfRow($hotel, ['occurred_at' => '2026-05-31 21:00:00']);
    $last = elfRow($hotel, ['occurred_at' => '2026-06-02 20:59:59']);
    $after = elfRow($hotel, ['occurred_at' => '2026-06-02 21:00:00']);

    expect(elfIds($this, $admin, 'from=2026-06-01&to=2026-06-02'))->toBe([$last, $first])
        ->not->toContain($before)->not->toContain($after);
});

it('names the filter that is wrong', function (string $query, string $key) {
    $seed = elfMixed();

    cmaRequest($this, $seed['admin'], 'GET', '/api/event-log?'.$query)->assertStatus(422)->assertJsonValidationErrors($key);
})->with([
    ['actor_kind=robot', 'actor_kind.0'],
    ['event_type=nothing.happened', 'event_type.0'],
    ['subject_type=spaceship', 'subject_type'],
    ['subject_id=0199a000-0000-7000-8000-000000000000', 'subject_type'],
    ['result=maybe', 'result'],
    ['ai_category=nope', 'ai_category.0'],
    ['ai_agent=nope', 'ai_agent'],
    ['ai_tool=NoSuchTool', 'ai_tool'],
    ['actor_id=12', 'actor_id'],
    ['from=01-06-2026', 'from'],
    ['from=2026-06-02&to=2026-06-01', 'to'],
]);

it('returns nothing for another hotel\'s ids, and does not offer its actions', function () {
    $mine = elfMixed();
    $theirs = elfMixed();
    elfRow($theirs['hotel'], ['event_type' => 'sale.voided']);

    expect(elfIds($this, $mine['admin'], "ai_run_id={$theirs['run']}"))->toBe([])
        ->and(elfIds($this, $mine['admin'], "actor_id={$theirs['admin']->id}"))->toBe([]);
    cmaRequest($this, $mine['admin'], 'GET', '/api/event-log?event_type=sale.voided')->assertStatus(422);
});

it('offers the actions, tools and staff of this hotel\'s log, deleted staff included and no guest', function () {
    $seed = elfMixed();
    $gone = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $seed['hotel']->id]);
    EventLog::withoutGlobalScope('hotel')->getQuery()->where('actor_id', $gone->id)->delete();
    elfRow($seed['hotel'], ['actor_type' => $gone->getMorphClass(), 'actor_id' => $gone->id, 'actor_kind' => 'user', 'actor_name' => 'Zed Gone']);
    $gone->delete();
    elfRow(elfMixed()['hotel'], ['event_type' => 'sale.voided']);

    $body = cmaRequest($this, $seed['admin'], 'GET', '/api/event-log/filters')->assertOk()->json('body');

    expect($body['event_types'])->toContain('booking.created', 'refused', 'task.updated')->not->toContain('sale.voided')
        ->and($body['ai_tools'])->toBe(['CreateBookingTool'])
        ->and(array_column($body['actors'], 'id'))->toEqualCanonicalizing([$seed['admin']->id, $gone->id])
        ->and($body['actor_kinds'])->toBe(['user', 'system', 'ai_agent', 'import'])
        ->and($body['results'])->toBe(['succeeded', 'refused', 'failed'])
        ->and($body['subject_types'])->toContain('booking', 'user', 'sale')
        ->and($body['ai_agents'][0])->toBe(['value' => 'concierge', 'label' => 'Concierge']);
});

it('offers a hotel no platform action or record type (spec 054)', function () {
    $hotel = cmaHotel();
    EventLogger::recordPlatform('platform.hotel.updated', $hotel);

    $body = cmaRequest($this, cmaAdmin($hotel), 'GET', '/api/event-log/filters')->assertOk()->json('body');

    expect(preg_grep('/^(platform|billing)\./', $body['event_types']))->toBe([])
        ->and(array_intersect($body['subject_types'], ['plan', 'order']))->toBe([]);
});
