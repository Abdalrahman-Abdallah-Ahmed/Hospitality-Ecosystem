<?php

use App\Ai\Agents\AdminAdvisorAgent;
use App\Ai\Tools\CreateActivityTool;
use App\Ai\Tools\CreateGuestTool;
use App\Ai\Tools\CreateRoomTool;
use App\Ai\Tools\CreateTaskTool;
use App\Ai\Tools\GetGuestsTool;
use App\Enums\CreatedBy;
use App\Enums\Priority;
use App\Enums\ReservationStatus;
use App\Enums\RoomStatusesEnum;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\Activity;
use App\Models\ActivityCategory;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Task;
use App\Models\TaskCategory;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Tools\Request;

uses(RefreshDatabase::class);

function toolHotel(string $name = 'Tool Hotel'): Hotel
{
    return Hotel::create([
        'name' => $name,
        'slug' => 'tool-'.uniqid(),
        'currency' => 'EUR',
    ]);
}

function toolAdmin(Hotel $hotel): User
{
    $admin = User::factory()->role(UserRole::ADMIN)->create();
    $admin->update(['hotel_id' => $hotel->id]);

    return $admin->fresh();
}

/**
 * Call a tool the way the AI package would: a bag of arguments, nothing else.
 */
function callTool(object $tool, array $arguments): string
{
    return (string) $tool->handle(new Request($arguments));
}

it('creates a room and refuses to duplicate an existing room number', function () {
    $hotel = toolHotel();
    $roomType = RoomType::create([
        'hotel_id' => $hotel->id,
        'name' => 'Suite',
        'max_occupancy' => 2,
        'adult_capacity' => 2,
        'child_capacity' => 0,
        'base_price' => 150,
        'is_active' => true,
    ]);
    $tool = new CreateRoomTool($hotel);

    $result = callTool($tool, [
        'room_number' => '203',
        'room_type' => 'Suite',
        'floor' => 2,
    ]);

    $room = Room::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->first();

    expect($result)->toContain('203')
        ->and($room->room_type_id)->toBe($roomType->id)
        // `floor` is a string column ("mezzanine", "G"), not an integer.
        ->and($room->floor)->toBe('2')
        // `status` is a plain string column, not a cast enum.
        ->and($room->status)->toBe(RoomStatusesEnum::AVAILABLE);

    // rooms has a unique index on (hotel_id, room_number). The tool must turn
    // that into a sentence the model can relay, not a database exception that
    // ends the conversation.
    $second = callTool($tool, ['room_number' => '203']);

    expect($second)->toContain('already exists')
        ->and(Room::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->count())->toBe(1);
});

it('creates the room type a new room names, or a default one when none is named', function () {
    $hotel = toolHotel();
    $tool = new CreateRoomTool($hotel);

    callTool($tool, ['room_number' => '301', 'room_type' => 'Family Suite']);
    callTool($tool, ['room_number' => '302']);
    callTool($tool, ['room_number' => '303', 'room_type' => 'family suite']);

    $types = RoomType::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->pluck('id', 'name');
    $rooms = Room::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->pluck('room_type_id', 'room_number');

    // With a type already present, an unnamed room reuses it instead of adding "Standard".
    expect($types->keys()->all())->toBe(['Family Suite'])
        ->and($rooms->all())->toBe([
            '301' => $types['Family Suite'],
            '302' => $types['Family Suite'],
            '303' => $types['Family Suite'],
        ]);
});

it('creates an activity and drops a category belonging to another hotel', function () {
    $hotel = toolHotel('Ours');
    $other = toolHotel('Theirs');

    $theirCategory = ActivityCategory::withoutGlobalScope('hotel')->create([
        'hotel_id' => $other->id,
        'name' => 'Their Excursions',
        'slug' => 'their-excursions',
    ]);

    $result = callTool(new CreateActivityTool($hotel), [
        'name' => 'Sunset Sailing',
        'description' => 'Two hours along the coast.',
        'price' => 85.0,
        'category_id' => $theirCategory->id,
    ]);

    $activity = Activity::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->first();

    // The activity is still created — but uncategorised, not filed under
    // another property's taxonomy. A model can produce any uuid it has seen.
    expect($result)->toContain('Sunset Sailing')
        ->and($activity->category_id)->toBeNull()
        ->and((float) $activity->price)->toBe(85.0)
        ->and($activity->currency)->toBe('EUR')   // falls back to the hotel's own
        ->and($activity->is_active)->toBeTrue();
});

it('creates a task, resolving the room by number and recording who asked', function () {
    $hotel = toolHotel();
    $admin = toolAdmin($hotel);

    $roomType = RoomType::create([
        'hotel_id' => $hotel->id,
        'name' => 'Double',
        'max_occupancy' => 2,
        'adult_capacity' => 2,
        'child_capacity' => 0,
        'base_price' => 120,
        'is_active' => true,
    ]);
    $room = Room::create(['hotel_id' => $hotel->id, 'room_number' => '512', 'room_type_id' => $roomType->id]);
    $team = Team::create(['hotel_id' => $hotel->id, 'name' => 'Engineering']);
    $category = TaskCategory::create(['hotel_id' => $hotel->id, 'team_id' => $team->id, 'name' => 'Repairs']);

    $result = callTool(new CreateTaskTool($hotel, $admin), [
        'title' => 'Fix the air conditioning',
        'description' => 'Guest reports it is blowing warm.',
        'priority' => Priority::HIGH->value,
        'room_number' => '512',
        'task_category_id' => $category->id,
        'assigned_to_team_id' => $team->id,
    ]);

    $task = Task::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->first();

    expect($result)->toContain('Fix the air conditioning')
        ->and($task->room_id)->toBe($room->id)
        ->and($task->task_category_id)->toBe($category->id)
        ->and($task->assigned_to_team_id)->toBe($team->id)
        ->and($task->priority)->toBe(Priority::HIGH)
        ->and($task->status)->toBe(TaskStatus::PENDING)
        // The row was written by the agent; the admin who asked for it is kept
        // separately, so "what wrote this" and "who wanted it" stay distinct.
        ->and($task->created_by)->toBe(CreatedBy::AI)
        ->and($task->created_by_user_id)->toBe($admin->id);
});

it('never assigns a task to another hotel\'s team or staff', function () {
    $hotel = toolHotel('Ours');
    $admin = toolAdmin($hotel);

    $other = toolHotel('Theirs');
    $theirTeam = Team::create(['hotel_id' => $other->id, 'name' => 'Their Crew']);
    $theirUser = User::factory()->role(UserRole::EMPLOYEE)->create();
    $theirUser->update(['hotel_id' => $other->id]);

    callTool(new CreateTaskTool($hotel, $admin), [
        'title' => 'Cross-tenant attempt',
        'assigned_to_team_id' => $theirTeam->id,
        'assigned_to_user_id' => $theirUser->id,
        'room_number' => '999',
    ]);

    $task = Task::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->first();

    // Dropped, not honoured. Assigning one hotel's task to another hotel's
    // team would put a staff member's work list in front of the wrong
    // property; an unassigned task is visible and fixable instead.
    expect($task)->not->toBeNull()
        ->and($task->assigned_to_team_id)->toBeNull()
        ->and($task->assigned_to_user_id)->toBeNull()
        ->and($task->room_id)->toBeNull();
});

it('records a guest and returns the existing one instead of duplicating', function () {
    $hotel = toolHotel();
    $tool = new CreateGuestTool($hotel);

    $first = callTool($tool, [
        'phone_number' => '+201234567890',
        'first_name' => 'Ada',
        'last_name' => 'Byron',
        'nationality' => 'GB',
    ]);

    expect($first)->toContain('Ada Byron');

    $guest = Guest::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->first();

    // A duplicate guest splits their stays, bookings and history in two, and
    // nothing downstream reports an error — it just quietly knows less.
    $second = callTool($tool, [
        'phone_number' => '+201234567890',
        'first_name' => 'Ada',
        'nationality' => 'FR',
    ]);

    expect($second)->toContain('already exists')
        ->and(Guest::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->count())->toBe(1)
        // And the existing record was left exactly as it was.
        ->and($guest->fresh()->nationality)->toBe('GB');
});

it('requires a phone number before creating a guest', function () {
    $hotel = toolHotel();

    $result = callTool(new CreateGuestTool($hotel), ['first_name' => 'Nameless']);

    expect($result)->toContain('phone number is required')
        ->and(Guest::withoutGlobalScope('hotel')->count())->toBe(0);
});

it('gives the admin advisor its create tools, each bound to the admin\'s own hotel', function () {
    $hotel = toolHotel();
    $admin = toolAdmin($hotel);

    $tools = collect(AdminAdvisorAgent::make(user: $admin)->tools())
        ->map(fn ($tool) => class_basename($tool->inner()))
        ->all();

    expect($tools)->toContain(
        'CreateReservationTool',
        'CreateRoomTool',
        'CreateActivityTool',
        'CreateTaskTool',
        'CreateGuestTool',
    );

    // Policies are quoted to guests as the hotel's own word, so the advisor
    // is deliberately not given a way to write one.
    expect($tools)->not->toContain('CreateHotelPolicyTool');
});

it('sends the model only the guest fields the advisor needs', function () {
    $hotel = toolHotel();
    $guest = Guest::create([
        'hotel_id' => $hotel->id,
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'email' => 'ada@example.com',
        'phone_number' => '+201151793758',
    ]);
    Reservation::create([
        'hotel_id' => $hotel->id,
        'guest_id' => $guest->id,
        'reservation_id' => 'RES-PII',
        'status' => ReservationStatus::CONFIRMED,
        'arrival_date' => now(),
        'departure_date' => now()->addDays(2),
    ]);

    $result = callTool(new GetGuestsTool($hotel), []);

    expect($result)->toContain('Ada Lovelace')
        ->toContain('RES-PII')
        ->not->toContain('ada@example.com')
        ->not->toContain('201151793758')
        ->not->toContain('identity_hash');
});

it('sets what an activity price covers (spec 046)', function () {
    $hotel = toolHotel();
    $basisOf = fn (string $name) => Activity::withoutGlobalScope('hotel')->where('name', $name)->first()?->price_basis?->value;

    callTool(new CreateActivityTool($hotel), ['name' => 'Kayak', 'price' => 10]);
    callTool(new CreateActivityTool($hotel), ['name' => 'Yacht', 'price' => 900, 'price_basis' => 'per_booking']);

    expect($basisOf('Kayak'))->toBe('per_person')
        ->and($basisOf('Yacht'))->toBe('per_booking')
        ->and(callTool(new CreateActivityTool($hotel), ['name' => 'Raft', 'price' => 9, 'price_basis' => 'per_boat']))->toContain('per_person or per_booking')
        ->and($basisOf('Raft'))->toBeNull();
});
