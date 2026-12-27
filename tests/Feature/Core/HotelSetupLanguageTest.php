<?php

use App\Models\ActivityCategory;
use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Models\RoomType;
use App\Models\StaffRole;
use App\Models\TaskCategory;
use App\Models\Team;
use App\Support\Housekeeping\HotelOperationalDefaults;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 053, FR-023: starter content is created in the hotel's default language,
| found again by its name in either language, and never renamed.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

it('names a new Arabic hotel\'s default teams and categories in Arabic', function () {
    $account = HotelGroup::create(['name' => 'Nile', 'slug' => 'nile']);

    blSuperAdmin()->postJson("/api/superadmin/accounts/{$account->id}/hotels", ['name' => 'Nile One', 'slug' => 'nile-one', 'language' => 'ar'])
        ->assertCreated();
    $hotel = Hotel::where('slug', 'nile-one')->sole();

    expect(hsNames(Team::class, $hotel))->toEqualCanonicalizing(['التدبير المنزلي', 'الصيانة'])
        ->and(hsNames(TaskCategory::class, $hotel))->toEqualCanonicalizing(['التنظيف', 'الفحص', 'الصيانة'])
        ->and(Team::find($hotel->housekeeping_team_id)->name)->toBe('التدبير المنزلي');
});

it('shows and creates Arabic starter content, whatever the screen\'s language', function () {
    [$owner, $hotel] = hsOwner();
    hotelSpeaks($hotel, 'ar');
    $this->withHeaders(['X-Locale' => 'en']);

    $resort = collect(hsCall($owner, 'GET', '/api/hotel-setup/catalog')->assertOk()->json('body.presets'))->firstWhere('key', 'resort');
    hsCall($owner, 'POST', '/api/hotel-setup', hsApplyBody('resort'))->assertCreated();

    expect(hsNames(RoomType::class, $hotel))->toEqualCanonicalizing(array_column($resort['room_types'], 'name'))
        ->and(hsNames(StaffRole::class, $hotel))->toEqualCanonicalizing(array_column($resort['staff_roles'], 'name'))
        ->and(hsNames(RoomType::class, $hotel))->each->toMatch('/^\p{Arabic}/u')
        ->and(hsNames(StaffRole::class, $hotel))->each->toMatch('/^\p{Arabic}/u');

    $slugs = ActivityCategory::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->pluck('slug', 'name');

    expect($slugs)->toHaveCount(6)
        ->and($slugs->unique())->toHaveCount(6)
        ->and($slugs['الرياضات المائية'])->toBe('water-sports')
        ->and($slugs->values())->each->toMatch('/^[a-z-]+$/');
});

it('reuses the English defaults of a hotel that changed to Arabic, and keeps their names', function () {
    [$owner, $hotel] = hsOwner();
    $before = $hotel->fresh()->only(['housekeeping_team_id', 'maintenance_team_id', 'cleaning_task_category_id']);
    hotelSpeaks($hotel, 'ar');

    $existing = hsCall($owner, 'POST', '/api/hotel-setup', hsApplyBody('resort'))->assertCreated()->json('body.existing');

    expect(hsNames(Team::class, $hotel))->toEqualCanonicalizing(['Housekeeping', 'Maintenance', 'المكتب الأمامي', 'تجربة النزلاء'])
        ->and(array_column($existing, 'key'))->toContain('team.housekeeping', 'team.maintenance', 'task_category.housekeeping.cleaning')
        ->and($hotel->fresh()->only(array_keys($before)))->toBe($before);
});

it('finds a default by its name in the other language', function (string $first, string $second) {
    [, $hotel] = hsOwner();
    Team::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->delete();
    $columns = ['housekeeping_team_id', 'maintenance_team_id', 'cleaning_task_category_id', 'inspection_task_category_id', 'maintenance_task_category_id'];
    $clear = fn () => $hotel->fresh()->forceFill(array_fill_keys($columns, null))->saveQuietly();

    $clear();
    hotelSpeaks($hotel, $first);
    HotelOperationalDefaults::ensure($hotel->fresh());
    $names = [hsNames(Team::class, $hotel), hsNames(TaskCategory::class, $hotel)];

    $clear();
    hotelSpeaks($hotel, $second);
    HotelOperationalDefaults::ensure($hotel->fresh());

    expect([hsNames(Team::class, $hotel), hsNames(TaskCategory::class, $hotel)])->toBe($names)
        ->and($names[0])->toHaveCount(2)
        ->and(array_filter($hotel->fresh()->only($columns)))->toHaveCount(5);
})->with(['English then Arabic' => ['en', 'ar'], 'Arabic then English' => ['ar', 'en']]);
