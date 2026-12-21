<?php

use App\Enums\Permission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/*
| Staff can see which activity bookings a change would end before making it
| (spec 046, FR-031).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    $this->travelTo('2026-10-05 09:00:00');
});

function rbImpact($test, $user, $reservation, array $query)
{
    return fdGet($test, $user, "/api/reservation/{$reservation->id}/activity-bookings/impact?".http_build_query($query));
}

it('previews exactly what each action then does, and writes nothing', function (string $action) {
    [$hotel, $reservation, $activity] = rbSetup();
    $admin = adminOfHotel($hotel);

    if ($action === 'check_out') {
        fdPost($this, $admin, "/api/reservation/{$reservation->id}/check-in")->assertOk();
    }

    $bookings = collect([
        rbBook($reservation, $activity, 0),
        rbBook($reservation, $activity, 1),
        $prepaid = rbBook($reservation, $activity, 1, ['charge_model' => 'prepaid']),
    ]);
    $this->travelTo('2026-10-05 11:00:00');

    $preview = rbImpact($this, $admin, $reservation, ['action' => $action])->assertOk()->json('body');

    expect($bookings->map(fn ($booking) => $booking->fresh()->status->value)->unique()->all())->toBe(['pending'])
        ->and($preview['kept_prepaid'][0]['reference'])->toBe($prepaid->reference)
        ->and($preview['cancelled'])->toHaveCount($action === 'check_out' ? 1 : 2);

    $result = match ($action) {
        'cancel' => abPatch($this, $admin, "/api/reservation/{$reservation->id}", ['status' => 'cancelled']),
        'no_show' => fdPost($this, $admin, "/api/reservation/{$reservation->id}/no-show"),
        'check_out' => fdPost($this, $admin, "/api/reservation/{$reservation->id}/check-out"),
        'delete' => $this->withHeaders(['X-API-KEY' => 'test-api-key'])->actingAs($admin, 'sanctum')->deleteJson("/api/reservation/{$reservation->id}"),
    };

    foreach (['cancelled', 'kept_prepaid'] as $list) {
        expect(array_column($result->assertOk()->json("body.activity_bookings.{$list}"), 'id'))->toBe(array_column($preview[$list], 'id'));
    }
})->with(['cancel', 'no_show', 'check_out', 'delete']);

it('is empty for rooms that would not end the reservation', function () {
    [$hotel, $reservation, $activity] = rbSetup(3);
    rbBook($reservation, $activity, 1);
    $admin = adminOfHotel($hotel);
    $ids = array_map(fn ($stay) => $stay->id, fdStays($reservation));
    $cancelled = fn (string $action, array $stayIds) => rbImpact($this, $admin, $reservation, ['action' => $action, 'stay_ids' => $stayIds])
        ->assertOk()->json('body.cancelled');

    expect($cancelled('no_show', [$ids[0], $ids[1]]))->toBe([])
        ->and($cancelled('no_show', $ids))->toHaveCount(1);

    fdPost($this, $admin, "/api/reservation/{$reservation->id}/check-in")->assertOk();
    expect($cancelled('check_out', [$ids[0]]))->toBe([])
        ->and($cancelled('check_out', $ids))->toHaveCount(1);
});

it('refuses an unknown action and another reservation\'s room', function () {
    [$hotel, $reservation] = rbSetup();
    [, $other] = rbSetup();
    $admin = adminOfHotel($hotel);

    rbImpact($this, $admin, $reservation, [])->assertStatus(422);
    rbImpact($this, $admin, $reservation, ['action' => 'explode'])->assertStatus(422);
    rbImpact($this, $admin, $reservation, ['action' => 'no_show', 'stay_ids' => [fdStays($other)[0]->id]])->assertStatus(422);
});

it('keeps another hotel out of the booking impact preview', function () {
    [, $reservation, $activity] = rbSetup();
    rbBook($reservation, $activity, 1);

    rbImpact($this, adminOfHotel(avHotel()), $reservation, ['action' => 'cancel'])->assertNotFound();
});

it('needs the permission of the action it previews, and no booking permission', function (string $action, Permission $permission) {
    [$hotel, $reservation, $activity] = rbSetup();
    rbBook($reservation, $activity, 1);
    $others = collect([
        Permission::RESERVATIONS_UPDATE, Permission::RESERVATIONS_NO_SHOW, Permission::STAYS_CHECK_OUT,
        Permission::RESERVATIONS_DELETE, Permission::RESERVATIONS_VIEW, Permission::BOOKINGS_VIEW,
    ])->reject(fn (Permission $other) => $other === $permission)->values()->all();

    rbImpact($this, employeeWithPermissions($hotel, [$permission]), $reservation, ['action' => $action])->assertOk();
    rbImpact($this, employeeWithPermissions($hotel, $others), $reservation, ['action' => $action])->assertForbidden();
})->with([
    ['cancel', Permission::RESERVATIONS_UPDATE],
    ['no_show', Permission::RESERVATIONS_NO_SHOW],
    ['check_out', Permission::STAYS_CHECK_OUT],
    ['delete', Permission::RESERVATIONS_DELETE],
]);

it('costs the same number of queries whatever the number of bookings', function () {
    [$hotel, $reservation, $activity] = rbSetup();
    $admin = adminOfHotel($hotel);
    $count = function () use ($admin, $reservation) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        rbImpact($this, $admin, $reservation, ['action' => 'cancel'])->assertOk();

        return tap(count(DB::getQueryLog()), fn () => DB::disableQueryLog());
    };

    rbBook($reservation, $activity, 1);
    $count();
    $one = $count();

    foreach (range(1, 4) as $day) {
        rbBook($reservation, $activity, $day);
    }

    expect($count())->toBe($one);
});
