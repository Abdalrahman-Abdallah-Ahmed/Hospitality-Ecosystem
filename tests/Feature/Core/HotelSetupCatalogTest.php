<?php

use App\Enums\Permission;
use App\Enums\PropertyPreset;
use App\Support\Setup\PresetCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 033: the presets, and the catalog endpoint built from them.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

/**
 * Every item key of a preset, in catalog order.
 *
 * @param  array<string, mixed>  $preset
 * @return list<string>
 */
function hsKeys(array $preset): array
{
    $keys = [];

    foreach (['room_types', 'staff_roles', 'activity_categories'] as $kind) {
        foreach ($preset[$kind] as $item) {
            $keys[] = $item['key'];
        }
    }

    foreach ($preset['teams'] as $team) {
        $keys[] = $team['key'];

        foreach ($team['task_categories'] as $category) {
            $keys[] = $category['key'];
        }
    }

    return $keys;
}

it('has one preset per preset case', function () {
    expect(array_map(fn (array $preset) => $preset['key'], PresetCatalog::all()))
        ->toBe(PropertyPreset::cases());
});

it('gives every item a unique key within its preset', function () {
    foreach (PresetCatalog::all() as $preset) {
        $keys = hsKeys($preset);

        expect($keys)->toBe(array_values(array_unique($keys)), $preset['key']->value);
    }
});

it('grants staff roles only existing permissions', function () {
    foreach (PresetCatalog::all() as $preset) {
        foreach ($preset['staff_roles'] as $role) {
            expect($role['permissions'])->not->toBeEmpty();

            foreach ($role['permissions'] as $permission) {
                expect($permission)->toBeInstanceOf(Permission::class);
            }
        }
    }
});

it('keeps recommendation approval and generation out of every preset role', function () {
    foreach (PresetCatalog::all() as $preset) {
        foreach ($preset['staff_roles'] as $role) {
            expect($role['permissions'])
                ->not->toContain(Permission::RECOMMENDATIONS_APPROVE)
                ->not->toContain(Permission::RECOMMENDATIONS_GENERATE);
        }
    }
});

it('gives every room type a capacity the room type rules accept', function () {
    foreach (PresetCatalog::all() as $preset) {
        foreach ($preset['room_types'] as $type) {
            expect($type['adult_capacity'])->toBeGreaterThanOrEqual(1)
                ->and($type['child_capacity'])->toBeGreaterThanOrEqual(0)
                ->and($type['adult_capacity'] + $type['child_capacity'])->toBeLessThanOrEqual($type['max_occupancy'])
                ->and($type['prefix_code'])->toMatch('/^[A-Z]{1,5}$/')
                ->and($type['unit'])->toBeIn(['room', 'bed']);
        }

        $codes = array_column($preset['room_types'], 'prefix_code');
        expect($codes)->toBe(array_values(array_unique($codes)));
    }
});

it('points every setting at a team or category of the same preset', function () {
    foreach (PresetCatalog::all() as $preset) {
        $keys = hsKeys($preset);

        expect(array_keys($preset['settings']))->toBe(PresetCatalog::SETTINGS);

        foreach ($preset['settings'] as $column => $key) {
            expect($keys)->toContain($key);
            expect($key)->toStartWith(str_ends_with($column, '_team_id') ? 'team.' : 'task_category.');
        }
    }
});

it('nests every task category under its own team key', function () {
    foreach (PresetCatalog::all() as $preset) {
        foreach ($preset['teams'] as $team) {
            $teamSlug = substr($team['key'], strlen('team.'));

            foreach ($team['task_categories'] as $category) {
                expect($category['key'])->toStartWith("task_category.{$teamSlug}.");
            }
        }
    }
});

it('reuses the default team and category names in every preset', function () {
    foreach (PresetCatalog::all() as $preset) {
        $teams = collect($preset['teams'])->keyBy('key');

        expect($teams['team.housekeeping']['name'])->toBe('Housekeeping')
            ->and($teams['team.maintenance']['name'])->toBe('Maintenance');

        $housekeeping = collect($teams['team.housekeeping']['task_categories'])->pluck('name');
        $maintenance = collect($teams['team.maintenance']['task_categories'])->pluck('name');

        expect($housekeeping)->toContain('Cleaning', 'Inspection')
            ->and($maintenance)->toContain('Maintenance');
    }
});

it('serves the catalog with the default teams marked as existing', function () {
    [$owner] = hsOwner();

    $body = hsCall($owner, 'GET', '/api/hotel-setup/catalog')->assertOk()->json('body');

    expect(collect($body['questions'])->pluck('key')->all())->toBe(['property_type', 'size', 'facilities'])
        ->and($body['questions'][0]['options'])->toBe(['hotel', 'resort', 'bnb', 'hostel', 'apartments', 'camp'])
        ->and(collect($body['presets'])->pluck('key')->all())->toContain('camp')
        ->and(collect($body['numbering_formats'])->pluck('key')->all())->toBe(['automatic', 'sequence', 'by_floor', 'type_prefix', 'building_block'])
        ->and($body['limits'])->toBe(['rooms_per_type' => 500, 'rooms_total' => 1000, 'max_price' => 99999999.99]);

    $city = collect($body['presets'])->firstWhere('key', 'city_hotel');
    $teams = collect($city['teams'])->keyBy('key');
    $housekeeping = collect($teams['team.housekeeping']['task_categories'])->keyBy('key');

    expect($teams['team.housekeeping']['exists'])->toBeTrue()
        ->and($teams['team.maintenance']['exists'])->toBeTrue()
        ->and($teams['team.front_office']['exists'])->toBeFalse()
        ->and($housekeeping['task_category.housekeeping.cleaning']['exists'])->toBeTrue()
        ->and($housekeeping['task_category.housekeeping.laundry']['exists'])->toBeFalse();

    // Only what would be created: the defaults are not counted.
    expect($city['summary'])->toBe(['room_types' => 5, 'teams' => 1, 'task_categories' => 4, 'staff_roles' => 4, 'activity_categories' => 4]);
});
