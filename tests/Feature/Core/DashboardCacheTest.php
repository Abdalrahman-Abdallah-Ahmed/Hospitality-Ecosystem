<?php

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/*
| Spec 017 (FR-023, SC-011, research R10): the dashboard is reused for 60
| seconds per hotel and day, read only after the permission check, and never
| shared between hotels.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

function dashboardFor(object $test, User $user)
{
    return $test->withHeaders(['X-API-KEY' => 'test-api-key'])->actingAs($user, 'sanctum')->getJson('/api/dashboard');
}

function pendingTaskFor(Hotel $hotel): Task
{
    return Task::create([
        'hotel_id' => $hotel->id,
        'title' => 'Fix '.uniqid(),
        'created_by' => 'manual',
        'status' => 'pending',
        'priority' => 'normal',
    ]);
}

it('recalculates the figures at most once within 60 seconds', function () {
    $hotel = makeHotel();
    $admin = adminOfHotel($hotel);

    $first = dashboardFor($this, $admin)->assertOk()->json('body');

    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });
    pendingTaskFor($hotel);
    $queries = 0;

    $second = dashboardFor($this, $admin)->assertOk()->json('body');
    $queriesWhenCached = $queries;

    expect($second)->toBe($first)
        ->and($second['pending_tasks'])->toBe($first['pending_tasks']);

    $this->travel(61)->seconds();

    expect(dashboardFor($this, $admin)->assertOk()->json('body.pending_tasks'))->toBe($first['pending_tasks'] + 1)
        // a cached answer only authenticates the user; it runs no summary query
        ->and($queriesWhenCached)->toBeLessThan(10);
});

it('never shows one hotel another hotel\'s figures', function () {
    $hotelA = makeHotel();
    $hotelB = makeHotel();
    pendingTaskFor($hotelA);
    pendingTaskFor($hotelA);

    $a = dashboardFor($this, adminOfHotel($hotelA))->assertOk()->json('body.pending_tasks');
    $b = dashboardFor($this, adminOfHotel($hotelB))->assertOk()->json('body.pending_tasks');

    expect($a)->toBe(2)->and($b)->toBe(0);
});

it('still refuses an employee without dashboard.view when a cached copy exists', function () {
    $hotel = makeHotel();
    dashboardFor($this, adminOfHotel($hotel))->assertOk();

    $employee = fdEmployee($hotel, [Permission::TASKS_VIEW]);

    dashboardFor($this, $employee)->assertForbidden();
});

it('keys the cache on what the caller can see, not on their home hotel', function () {
    $hotelA = makeHotel();
    $hotelB = makeHotel();
    pendingTaskFor($hotelA);
    pendingTaskFor($hotelB);
    pendingTaskFor($hotelB);

    // An employee based at hotel A who is also a member of hotel B sees both
    // hotels' figures (employees keep their whole scope, spec 025)...
    $employee = spUser($hotelA, [$hotelB], UserRole::EMPLOYEE);
    expect(dashboardFor($this, $employee)->assertOk()->json('body.pending_tasks'))->toBe(3);

    // ...which must never be served to that hotel's own admin.
    expect(dashboardFor($this, adminOfHotel($hotelA))->assertOk()->json('body.pending_tasks'))->toBe(1);
});

it('serves nested rooms and VIP stays from the cache, not empty objects', function () {
    // Serialize like the production stores, with object unserializing off
    // (cache.serializable_classes = false), so a nested resource left in the
    // cached array would come back as an incomplete class and encode as {}.
    config(['cache.stores.array.serialize' => true]);
    app('cache')->forgetDriver('array');

    [$hotel, $type, [$room]] = fdHotel(1);
    $reservation = fdBook($hotel, $type, [$room->id]);
    $reservation->guest->update(['is_vip' => true]);

    $fresh = dashboardFor($this, adminOfHotel($hotel))->assertOk()->json('body');
    $cached = dashboardFor($this, adminOfHotel($hotel))->assertOk()->json('body');

    expect($cached['today_arrivals'][0]['rooms'])->toBeArray()->toBeList()->not->toBeEmpty()
        ->and($cached['today_arrivals'][0]['rooms'][0]['room_type'])->toBeArray()->not->toBeEmpty()
        ->and($cached['vip_guests'][0]['stays'])->toBeArray()->toBeList()->not->toBeEmpty()
        ->and($cached)->toBe($fresh);
});

it('answers each caller in their language from one cached copy (spec 053)', function () {
    $hotel = makeHotel();
    $admin = adminOfHotel($hotel);
    pendingTaskFor($hotel);

    $arabic = $this->withHeaders(['X-Locale' => 'ar']);
    $first = dashboardFor($arabic, $admin)->assertOk()->assertJsonPath('message', 'تم جلب بيانات الصفحة الرئيسية.');
    $second = dashboardFor($this->withHeaders(['X-Locale' => 'en']), $admin)->assertOk()->assertJsonPath('message', 'Dashboard data fetched successfully.');

    expect($second->json('body.pending_tasks'))->toBe($first->json('body.pending_tasks'));
});
