<?php

use App\Enums\RoomNumberingFormat;
use App\Support\Setup\RoomNumberPlanner;
use Illuminate\Validation\ValidationException;

/*
| Spec 033, Room numbering: the five formats, skipped numbers, and limits.
| The planner is pure, so no database is needed.
*/

/**
 * @param  array<string, mixed>  $settings
 * @param  list<string>  $taken
 * @param  list<array{key: string, count: int}>|null  $ordered
 * @return array{rooms: list<array<string, mixed>>, skipped: list<string>}
 */
function rnPlan(RoomNumberingFormat $format, array $settings = [], array $taken = [], ?array $ordered = null): array
{
    return (new RoomNumberPlanner)->plan(
        $ordered ?? [['key' => 'room_type.double', 'count' => 3], ['key' => 'room_type.twin', 'count' => 2]],
        $format,
        $settings,
        ['room_type.double' => 'DBL', 'room_type.twin' => 'TWN'],
        $taken,
    );
}

/**
 * @param  array{rooms: list<array<string, mixed>>}  $plan
 * @return list<string>
 */
function rnNumbers(array $plan, ?string $key = null): array
{
    return array_values(array_map(
        fn (array $room) => $room['room_number'],
        array_filter($plan['rooms'], fn (array $room) => $key === null || $room['key'] === $key),
    ));
}

it('numbers automatically from 101, grouped by room type', function () {
    $plan = rnPlan(RoomNumberingFormat::AUTOMATIC);

    expect(rnNumbers($plan, 'room_type.double'))->toBe(['101', '102', '103'])
        ->and(rnNumbers($plan, 'room_type.twin'))->toBe(['104', '105'])
        ->and($plan['skipped'])->toBe([]);
});

it('numbers by floor and records the floor', function () {
    $plan = rnPlan(RoomNumberingFormat::BY_FLOOR, ['first_floor' => 1, 'per_floor' => 2]);

    expect(rnNumbers($plan, 'room_type.double'))->toBe(['101', '102', '201'])
        ->and(rnNumbers($plan, 'room_type.twin'))->toBe(['202', '301'])
        ->and(array_column($plan['rooms'], 'floor'))->toBe(['1', '1', '2', '2', '3']);
});

it('numbers with a room-type prefix, each type counting on its own', function () {
    $plan = rnPlan(RoomNumberingFormat::TYPE_PREFIX, ['pad' => 2]);

    expect(rnNumbers($plan))->toBe(['DBL-01', 'DBL-02', 'DBL-03', 'TWN-01', 'TWN-02']);
});

it('takes given prefix codes over the catalog ones', function () {
    $plan = rnPlan(RoomNumberingFormat::TYPE_PREFIX, ['codes' => ['room_type.twin' => 'TW']]);

    expect(rnNumbers($plan, 'room_type.twin'))->toBe(['TW-01', 'TW-02']);
});

it('numbers by building block and records the building', function () {
    $plan = rnPlan(RoomNumberingFormat::BUILDING_BLOCK, ['per_block' => 2]);

    expect(rnNumbers($plan))->toBe(['A-101', 'A-102', 'B-101', 'B-102', 'C-101'])
        ->and(array_column($plan['rooms'], 'building'))->toBe(['A', 'A', 'B', 'B', 'C']);
});

it('numbers a simple padded sequence', function () {
    $plan = rnPlan(RoomNumberingFormat::SEQUENCE, ['start' => 1, 'pad' => 3]);

    expect(rnNumbers($plan))->toBe(['001', '002', '003', '004', '005']);
});

it('skips numbers the hotel already uses and reports them', function () {
    $plan = rnPlan(RoomNumberingFormat::AUTOMATIC, taken: ['101', '104']);

    expect(rnNumbers($plan))->toBe(['102', '103', '105', '106', '107'])
        ->and($plan['skipped'])->toBe(['101', '104']);
});

it('leaves out room types with no rooms', function () {
    $plan = rnPlan(RoomNumberingFormat::AUTOMATIC, ordered: [['key' => 'room_type.double', 'count' => 0], ['key' => 'room_type.twin', 'count' => 1]]);

    expect($plan['rooms'])->toBe([['key' => 'room_type.twin', 'room_number' => '101', 'floor' => null, 'building' => null]]);
});

it('refuses settings it cannot number with', function (RoomNumberingFormat $format, array $settings, string $field, ?array $ordered = null) {
    try {
        rnPlan($format, $settings, ordered: $ordered);
        $this->fail('Expected a validation error');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey($field);
    }
})->with([
    'past floor 99' => [RoomNumberingFormat::BY_FLOOR, ['first_floor' => 99, 'per_floor' => 2], 'numbering.settings.per_floor'],
    'past block Z' => [RoomNumberingFormat::BUILDING_BLOCK, ['first_block' => 'Z', 'per_block' => 2], 'numbering.settings.per_block'],
    'rooms per floor out of range' => [RoomNumberingFormat::BY_FLOOR, ['per_floor' => 100], 'numbering.settings.per_floor'],
    'start out of range' => [RoomNumberingFormat::SEQUENCE, ['start' => 0], 'numbering.settings.start'],
    'pad not an option' => [RoomNumberingFormat::SEQUENCE, ['pad' => 5], 'numbering.settings.pad'],
    'first block not a letter' => [RoomNumberingFormat::BUILDING_BLOCK, ['first_block' => 'a'], 'numbering.settings.first_block'],
    'code not capitals' => [RoomNumberingFormat::TYPE_PREFIX, ['codes' => ['room_type.double' => 'db1']], 'numbering.settings.codes.room_type.double'],
    'duplicate codes' => [RoomNumberingFormat::TYPE_PREFIX, ['codes' => ['room_type.double' => 'RM', 'room_type.twin' => 'RM']], 'numbering.settings.codes.room_type.twin'],
]);
