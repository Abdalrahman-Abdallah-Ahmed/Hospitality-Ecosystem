<?php

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\EventLog;
use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Models\Team;
use App\Models\User;
use App\Support\Settings\HotelSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/*
| Spec 039, User Story 1: one settings area, account defaults that hotels
| inherit, per-section permissions and an audit of every change
| (quickstart Q1, Q3, Q5).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

/** @return array{0: User, 1: Hotel, 2: Hotel} the owner, their first hotel and a second one */
function hstAccount(): array
{
    [$owner, $hotel] = hsOwner('Settings Hotel');
    $second = Hotel::create([
        'name' => 'Second Hotel',
        'slug' => 'second-hotel-'.uniqid(),
        'currency' => 'EGP',
        'hotel_group_id' => $hotel->hotel_group_id,
    ]);

    return [$owner, $hotel, $second];
}

function hstCall(User $user, string $method, string $uri, array $payload = [], ?Hotel $hotel = null): TestResponse
{
    return spRequest(test(), $user, $method, $uri, $payload, $hotel ? ['X-Hotel-Id' => $hotel->id] : []);
}

it('lets a hotel inherit an account default, override it and reset it', function () {
    [$owner, $hotel, $second] = hstAccount();

    hstCall($owner, 'PATCH', '/api/settings/account/general', ['values' => ['branding' => ['primary_color' => '#000080']]])->assertOk();

    hstCall($owner, 'GET', '/api/settings/hotel/general', hotel: $hotel)->assertOk()
        ->assertJsonPath('body.branding.value.primary_color', '#000080')
        ->assertJsonPath('body.branding.source', 'account')
        ->assertJsonPath('body.branding.account_value.primary_color', '#000080');

    hstCall($owner, 'PATCH', '/api/settings/hotel/general', ['values' => ['branding' => ['primary_color' => '#00FF00']]], $hotel)->assertOk()
        ->assertJsonPath('body.branding.value.primary_color', '#00FF00')
        ->assertJsonPath('body.branding.source', 'hotel');

    hstCall($owner, 'GET', '/api/settings/hotel/general', hotel: $second)
        ->assertJsonPath('body.branding.value.primary_color', '#000080');

    // The account changes: only the hotel without an override follows.
    hstCall($owner, 'PATCH', '/api/settings/account/general', ['values' => ['branding' => ['primary_color' => '#800000']]])->assertOk();

    hstCall($owner, 'GET', '/api/settings/hotel/general', hotel: $hotel)->assertJsonPath('body.branding.value.primary_color', '#00FF00');
    hstCall($owner, 'GET', '/api/settings/hotel/general', hotel: $second)->assertJsonPath('body.branding.value.primary_color', '#800000');

    hstCall($owner, 'PATCH', '/api/settings/hotel/general', ['reset' => ['branding']], $hotel)->assertOk()
        ->assertJsonPath('body.branding.value.primary_color', '#800000')
        ->assertJsonPath('body.branding.source', 'account');
});

it('gates each hotel section by its own permission', function () {
    [, $hotel] = hstAccount();
    $viewer = fdEmployee($hotel, [Permission::OPERATIONS_SETTINGS_VIEW]);
    $editor = fdEmployee($hotel, [Permission::OPERATIONS_SETTINGS_VIEW, Permission::OPERATIONS_SETTINGS_UPDATE]);
    $noRole = User::factory()->role(UserRole::EMPLOYEE)->create(['hotel_id' => $hotel->id]);

    hstCall($viewer, 'GET', '/api/settings/hotel/operations')->assertOk();
    hstCall($viewer, 'PATCH', '/api/settings/hotel/operations', ['values' => ['inspection_required' => true]])->assertForbidden();
    expect((bool) $hotel->fresh()->inspection_required)->toBeFalse();

    hstCall($editor, 'PATCH', '/api/settings/hotel/operations', ['values' => ['inspection_required' => true]])->assertOk();
    expect((bool) $hotel->fresh()->inspection_required)->toBeTrue()
        ->and($hotel->fresh()->inspection_required_since)->not->toBeNull();

    hstCall($noRole, 'GET', '/api/settings/hotel/operations')->assertForbidden();
    hstCall($viewer, 'GET', '/api/settings/hotel/general')->assertForbidden();
});

it('lists only the sections the user may view, with what they may do', function () {
    [, $hotel] = hstAccount();
    $viewer = fdEmployee($hotel, [Permission::OPERATIONS_SETTINGS_VIEW]);

    $body = hstCall($viewer, 'GET', '/api/settings/hotel')->assertOk()->json('body');

    expect(array_keys($body['sections']))->toBe(['operations'])
        ->and($body['permissions']['operations'])->toBe(['view' => true, 'update' => false])
        ->and($body['permissions']['general'])->toBe(['view' => false, 'update' => false]);

    hstCall(fdEmployee($hotel, []), 'GET', '/api/settings/hotel')->assertForbidden();
});

it('records one settings_updated event per change, naming only what changed', function () {
    [$owner, $hotel] = hstAccount();

    hstCall($owner, 'PATCH', '/api/settings/hotel/general', ['values' => ['language' => 'ar', 'timezone' => $hotel->timezone]], $hotel)->assertOk();

    $event = EventLog::query()->where('event_type', 'hotel.settings_updated')->sole();
    expect($event->changes)->toBe(['language' => ['from' => 'en', 'to' => 'ar']])
        ->and($event->context['level'])->toBe('hotel')
        ->and($event->context['section'])->toBe('general');

    // Nothing changes: nothing is recorded.
    hstCall($owner, 'PATCH', '/api/settings/hotel/general', ['values' => ['language' => 'ar']], $hotel)->assertOk();
    expect(EventLog::query()->where('event_type', 'hotel.settings_updated')->count())->toBe(1);
});

it('keeps the operational default rules', function () {
    [$owner, $hotel] = hstAccount();
    [, $other] = adminWithHotel();
    $foreign = Team::withoutGlobalScope('hotel')->create(['hotel_id' => $other->id, 'name' => 'Theirs', 'is_active' => true]);

    // Another hotel's team: refused as before the move (403).
    hstCall($owner, 'PATCH', '/api/settings/hotel/operations', ['values' => ['housekeeping_team_id' => $foreign->id]], $hotel)
        ->assertForbidden();
    $inactive = Team::create(['hotel_id' => $hotel->id, 'name' => 'Closed', 'is_active' => false]);
    hstCall($owner, 'PATCH', '/api/settings/hotel/operations', ['values' => ['housekeeping_team_id' => $inactive->id, 'cleaning_task_category_id' => null]], $hotel)
        ->assertUnprocessable();

    hstCall($owner, 'PATCH', '/api/settings/hotel/operations', ['values' => ['guest_memories_enabled' => false]], $hotel)->assertOk();
    expect(EventLog::query()->where('event_type', 'hotel.guest_memories_toggled')->count())->toBe(1)
        ->and((bool) $hotel->fresh()->guest_memories_enabled)->toBeFalse();
});

it('refuses unknown sections and fields, set-and-reset, and resetting a hotel-only field', function () {
    [$owner, $hotel] = hstAccount();

    hstCall($owner, 'GET', '/api/settings/hotel/nonsense', hotel: $hotel)->assertNotFound();
    hstCall($owner, 'GET', '/api/settings/hotel/credit_budget', hotel: $hotel)->assertNotFound();
    hstCall($owner, 'PATCH', '/api/settings/hotel/general', ['values' => ['colour' => 'red']], $hotel)
        ->assertUnprocessable()->assertJsonValidationErrors(['values.colour']);
    hstCall($owner, 'PATCH', '/api/settings/hotel/general', ['values' => ['language' => 'ar'], 'reset' => ['language']], $hotel)
        ->assertUnprocessable()->assertJsonValidationErrors(['reset.language']);
    hstCall($owner, 'PATCH', '/api/settings/hotel/general', ['reset' => ['currency']], $hotel)
        ->assertUnprocessable()->assertJsonValidationErrors(['reset.currency']);
    hstCall($owner, 'PATCH', '/api/settings/hotel/general', ['values' => ['language' => 'fr']], $hotel)
        ->assertUnprocessable()->assertJsonValidationErrors(['values.language']);
});

it('validates proactive settings as a whole and keeps the keys not sent', function () {
    [$owner, $hotel] = hstAccount();

    hstCall($owner, 'PATCH', '/api/settings/hotel/ai_concierge', ['values' => ['proactive' => ['volume' => 3]]], $hotel)
        ->assertUnprocessable();
    hstCall($owner, 'PATCH', '/api/settings/hotel/ai_concierge', ['values' => ['proactive' => ['daily_cap' => 9]]], $hotel)
        ->assertUnprocessable();

    hstCall($owner, 'PATCH', '/api/settings/hotel/ai_concierge', ['values' => ['proactive' => ['enabled' => true]]], $hotel)->assertOk();
    hstCall($owner, 'PATCH', '/api/settings/hotel/ai_concierge', ['values' => ['proactive' => ['quiet_hours' => ['start' => '22:00']]]], $hotel)->assertOk();

    $settings = $hotel->fresh()->proactiveSettings();
    expect($settings->enabled)->toBeTrue()
        ->and($settings->quietStart)->toBe('22:00')
        ->and($settings->quietEnd)->toBe('09:00')
        ->and($settings->dailyCap)->toBe(1);
});

it('keeps a moved hotel\'s overrides and follows the new account for the rest', function () {
    [$owner, $hotel] = hstAccount();
    hstCall($owner, 'PATCH', '/api/settings/account/general', ['values' => ['language' => 'ar']])->assertOk();
    hstCall($owner, 'PATCH', '/api/settings/hotel/general', ['values' => ['branding' => ['primary_color' => '#111111']]], $hotel)->assertOk();

    $other = HotelGroup::create(['name' => 'Other Group', 'slug' => 'other-group-'.uniqid()]);
    $hotel->forceFill(['hotel_group_id' => $other->id])->saveQuietly();

    $settings = HotelSettings::for($hotel->fresh());
    expect($settings->get('general.branding.primary_color'))->toBe('#111111')
        ->and($settings->get('general.language'))->toBe('en')
        ->and($settings->source('general.language'))->toBe('default');
});

it('stores a logo for the hotel the request works in only', function () {
    Storage::fake('local');
    [$owner, $hotel, $second] = hstAccount();
    $editor = fdEmployee($hotel, [Permission::GENERAL_SETTINGS_VIEW, Permission::GENERAL_SETTINGS_UPDATE]);
    $viewer = fdEmployee($hotel, [Permission::GENERAL_SETTINGS_VIEW]);
    $logo = fn () => ['logo' => UploadedFile::fake()->image('logo.png', 300, 300)];

    hstCall($viewer, 'POST', '/api/settings/hotel/general/logo', $logo())->assertForbidden();

    $path = hstCall($editor, 'POST', '/api/settings/hotel/general/logo', $logo())->assertOk()
        ->assertJsonPath('body.branding.source', 'hotel')
        ->json('body.branding.value.logo_path');

    expect($path)->toStartWith("settings/hotel/{$hotel->id}/")
        ->and(Storage::disk('local')->exists($path))->toBeTrue()
        ->and($second->fresh()->settings)->toBe([]);

    // The path is the server's to set, never the client's.
    hstCall($owner, 'PATCH', '/api/settings/hotel/general', ['values' => ['branding' => ['logo_path' => 'settings/hotel/other/x.png']]], $hotel)
        ->assertUnprocessable();

    // A later branding change still works with the stored logo in place.
    hstCall($editor, 'PATCH', '/api/settings/hotel/general', ['values' => ['branding' => ['primary_color' => '#222222']]])->assertOk()
        ->assertJsonPath('body.branding.value.logo_path', $path);

    // A new logo, of another type, takes the old file's place on disk.
    $replaced = hstCall($editor, 'POST', '/api/settings/hotel/general/logo', ['logo' => UploadedFile::fake()->image('logo.jpg', 300, 300)])
        ->assertOk()->json('body.branding.value.logo_path');
    expect(Storage::disk('local')->exists($path))->toBeFalse()
        ->and(Storage::disk('local')->exists($replaced))->toBeTrue();
    $path = $replaced;

    hstCall($editor, 'DELETE', '/api/settings/hotel/general/logo')->assertOk();
    expect(Storage::disk('local')->exists($path))->toBeFalse();

    hstCall($editor, 'POST', '/api/settings/elsewhere/general/logo', $logo())->assertNotFound();
});

it('keeps invoice details, inheriting all but the hotel\'s own number sequence', function () {
    Storage::fake('local');
    [$owner, $hotel] = hstAccount();

    hstCall($owner, 'PATCH', '/api/settings/account/invoice', ['values' => ['number_prefix' => 'GRP-', 'legal_name' => 'Group LLC']])->assertOk();
    hstCall($owner, 'PATCH', '/api/settings/hotel/invoice', ['values' => ['next_number' => 0]], $hotel)->assertUnprocessable();

    hstCall($owner, 'PATCH', '/api/settings/hotel/invoice', ['values' => ['next_number' => 1001, 'number_prefix' => 'INV-']], $hotel)->assertOk()
        ->assertJsonPath('body.number_prefix.value', 'INV-')
        ->assertJsonPath('body.number_prefix.source', 'hotel')
        ->assertJsonPath('body.legal_name.value', 'Group LLC')
        ->assertJsonPath('body.legal_name.source', 'account')
        ->assertJsonPath('body.next_number.value', 1001);

    // The account has no number sequence of its own.
    hstCall($owner, 'PATCH', '/api/settings/account/invoice', ['values' => ['next_number' => 5]])->assertUnprocessable();

    hstCall($owner, 'POST', '/api/settings/hotel/invoice/logo', ['logo' => UploadedFile::fake()->image('logo.png', 300, 300)], $hotel)->assertOk()
        ->assertJsonPath('body.logo_path.source', 'hotel');
});

it('chooses how bookings are confirmed and how guests hear about them, per hotel (spec 048)', function () {
    [$owner, $hotel, $second] = hstAccount();
    $uri = '/api/settings/hotel/bookings';

    hstCall($owner, 'GET', $uri, hotel: $hotel)->assertOk()->assertExactJson(['message' => 'Settings fetched successfully.', 'code' => 200, 'body' => [
        'confirmation_mode' => ['value' => 'instant', 'source' => 'default'],
        'guest_whatsapp_updates' => ['value' => true, 'source' => 'default'],
        'guest_email_updates' => ['value' => true, 'source' => 'default'],
    ]]);

    hstCall($owner, 'PATCH', $uri, ['values' => ['confirmation_mode' => 'staff_approval', 'guest_email_updates' => false]], $hotel)->assertOk()
        ->assertJsonPath('body.confirmation_mode.value', 'staff_approval')
        ->assertJsonPath('body.guest_whatsapp_updates.value', true)
        ->assertJsonPath('body.guest_email_updates.value', false);

    expect(EventLog::where('event_type', 'hotel.settings_updated')->latest('id')->first()->changes)
        ->toHaveKeys(['confirmation_mode', 'guest_email_updates']);

    hstCall($owner, 'GET', $uri, hotel: $second)->assertJsonPath('body.confirmation_mode.value', 'instant');

    hstCall($owner, 'PATCH', $uri, ['values' => ['confirmation_mode' => 'maybe']], $hotel)->assertStatus(422);
    hstCall($owner, 'PATCH', $uri, ['values' => ['guest_email_updates' => 'sometimes']], $hotel)->assertStatus(422);
    hstCall($owner, 'GET', '/api/settings/account/bookings')->assertNotFound();
});
