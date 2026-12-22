<?php

use App\Ai\Agents\GuestConciergeAgent;
use App\Enums\InboundMessageStatus;
use App\Enums\PhoneProblem;
use App\Enums\UserRole;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\User;
use App\Models\WhatsAppInboundMessage;
use App\Services\GuestContactService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
| Spec 047: a guest's phone number is saved with its country code, so the
| number WhatsApp sends ("201121212122") finds the guest typed as
| "01121212122" instead of being ignored.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config([
        'app.api_key' => 'test-api-key',
        'services.whatsapp.verify_token' => 'test-verify-token',
        'services.whatsapp.app_secret' => 'test-app-secret',
        'services.whatsapp.phone_number_id' => 'test-phone-number-id',
        'services.whatsapp.access_token' => 'test-access-token',
    ]);
    Http::fake(['graph.facebook.com/*/messages' => Http::response(['messages' => [['id' => 'wamid.test']]], 200)]);
});

/** An admin working at a hotel in the given country (none when null). */
function gpAdmin(?string $country = 'EG'): array
{
    $admin = User::factory()->role(UserRole::ADMIN)->create();
    $hotel = Hotel::create([
        'name' => 'Phone Hotel '.$admin->id,
        'slug' => 'phone-hotel-'.$admin->id,
        'currency' => 'USD',
        'country_code' => $country,
    ]);
    $admin->update(['hotel_id' => $hotel->id]);

    return [$admin->fresh(), $hotel];
}

function gpPost($test, User $admin, array $payload)
{
    return $test->withHeaders(['X-API-KEY' => 'test-api-key'])->actingAs($admin, 'sanctum')->postJson('/api/guest', ['hotel_id' => $admin->hotel_id, ...$payload]);
}

function gpInbound($test, string $from, string $text = 'Hello'): void
{
    $payload = ['entry' => [['changes' => [['value' => ['messages' => [['from' => $from, 'text' => ['body' => $text]]]]]]]]];
    $signature = 'sha256='.hash_hmac('sha256', json_encode($payload), 'test-app-secret');

    $test->postJson('/api/whatsapp', $payload, ['X-Hub-Signature-256' => $signature])->assertOk();
}

it('recognises on WhatsApp a guest saved with a local number', function () {
    [$admin, $hotel] = gpAdmin();

    gpPost($this, $admin, ['first_name' => 'Hany', 'phone_number' => '01121212122'])
        ->assertCreated()
        ->assertJsonPath('body.phone_number', '+201121212122');

    GuestConciergeAgent::fake(['Welcome, Hany!']);
    gpInbound($this, '201121212122');

    expect(WhatsAppInboundMessage::where('status', InboundMessageStatus::IGNORED)->exists())->toBeFalse()
        ->and(WhatsAppInboundMessage::sole()->hotel_id)->toBe($hotel->id);
    Http::assertSent(fn ($request) => ($request['text']['body'] ?? null) === 'Welcome, Hany!');
});

it('saves every accepted form of one number as one guest', function (string $typed) {
    [$admin, $hotel] = gpAdmin();

    $first = gpPost($this, $admin, ['first_name' => 'Hany', 'phone_number' => '01121212122'])->assertCreated();
    $again = gpPost($this, $admin, ['phone_number' => $typed])->assertCreated();

    expect($again->json('body.id'))->toBe($first->json('body.id'))
        ->and($again->json('body.phone_number'))->toBe('+201121212122')
        ->and(Guest::where('hotel_id', $hotel->id)->count())->toBe(1);
})->with([
    'with its country code' => '201121212122',
    'with a plus' => '+201121212122',
    'with spaces' => '+20 112 121 2122',
    'with the double-zero prefix' => '0020 112 121 2122',
    'with dashes' => '+20-112-121-2122',
    'in arabic digits' => '٠١١٢١٢١٢١٢٢',
]);

it('keeps the country of a foreign guest', function () {
    [$admin] = gpAdmin('EG');

    gpPost($this, $admin, ['first_name' => 'Jonas', 'phone_number' => '+49 1512 3456789'])
        ->assertCreated()
        ->assertJsonPath('body.phone_number', '+4915123456789');
});

it('completes the number when a guest\'s phone is changed to a local one', function () {
    [$admin, $hotel] = gpAdmin();
    $guest = Guest::create(['hotel_id' => $hotel->id, 'first_name' => 'Hany', 'phone_number' => '+201121212122']);

    $this->withHeaders(['X-API-KEY' => 'test-api-key'])->actingAs($admin, 'sanctum')
        ->putJson("/api/guest/{$guest->id}", ['phone_number' => '01001234567'])
        ->assertOk()
        ->assertJsonPath('body.phone_number', '+201001234567');

    expect($guest->fresh()->phone_number)->toBe('+201001234567');
});

it('fingerprints the guest by the full number', function () {
    [, $hotel] = gpAdmin();

    $guest = Guest::create(['hotel_id' => $hotel->id, 'phone_number' => '01121212122']);

    expect($guest->phone_number)->toBe('+201121212122')
        ->and($guest->identity_hash)->toBe('phone:'.hash('sha256', '201121212122'));
});

it('uses the account country when the hotel has none', function () {
    [$admin, $hotel] = gpAdmin(null);
    $hotel->hotelGroup()->update(['country_code' => 'EG']);

    gpPost($this, $admin, ['first_name' => 'Hany', 'phone_number' => '01121212122'])
        ->assertCreated()
        ->assertJsonPath('body.phone_number', '+201121212122');
});

it('still ignores a message from a number nobody has', function () {
    [$admin] = gpAdmin();
    gpPost($this, $admin, ['first_name' => 'Hany', 'phone_number' => '01121212122'])->assertCreated();

    GuestConciergeAgent::fake(['must not be used']);
    gpInbound($this, '201999999999');

    expect(WhatsAppInboundMessage::sole()->status)->toBe(InboundMessageStatus::IGNORED);
    GuestConciergeAgent::assertNotPrompted(fn () => true);
});

// --- A number that cannot be completed is refused (story 2) ----------------

it('refuses a number that is not valid, saving nothing, in English or Arabic by the user\'s language', function (string $locale) {
    [$admin, $hotel] = gpAdmin('EG');
    $admin->forceFill(['locale' => $locale])->save();

    gpPost($this, $admin, ['first_name' => 'Hany', 'phone_number' => '0112121'])
        ->assertStatus(422)
        ->assertJsonPath('errors.phone_number.0', __('phone.phone_unrecognized', [], $locale));

    expect(Guest::where('hotel_id', $hotel->id)->count())->toBe(0);
})->with(['en', 'ar']);

it('says what to type when the hotel has no country, and accepts the full number', function () {
    [$admin, $hotel] = gpAdmin(null);

    gpPost($this, $admin, ['first_name' => 'Hany', 'phone_number' => '01121212122'])
        ->assertStatus(422)
        ->assertJsonPath('errors.phone_number.0', __('phone.phone_country_unknown', [], 'en'));
    expect(Guest::where('hotel_id', $hotel->id)->count())->toBe(0);

    gpPost($this, $admin, ['first_name' => 'Hany', 'phone_number' => '+201121212122'])
        ->assertCreated()
        ->assertJsonPath('body.phone_number', '+201121212122');
});

it('tells the two refusals apart', function () {
    expect(__('phone.phone_unrecognized', [], 'en'))->not->toBe(__('phone.phone_country_unknown', [], 'en'))
        ->and(__('phone.phone_unrecognized', [], 'ar'))->not->toBe(__('phone.phone_country_unknown', [], 'ar'))
        ->and(__('phone.phone_unrecognized', [], 'ar'))->not->toBe(__('phone.phone_unrecognized', [], 'en'));
});

it('answers in the browser language when nobody is signed in', function () {
    expect(PhoneProblem::UNRECOGNIZED->message('ar'))->toBe(__('phone.phone_unrecognized', [], 'ar'));
});

it('accepts a guest with no phone at all', function () {
    [$admin] = gpAdmin('EG');

    gpPost($this, $admin, ['first_name' => 'Hany', 'email' => 'hany@example.test'])
        ->assertCreated()
        ->assertJsonPath('body.phone_number', null);
});

it('refuses a bad number even when the email already belongs to a guest', function () {
    [$admin, $hotel] = gpAdmin('EG');
    $existing = Guest::create(['hotel_id' => $hotel->id, 'email' => 'hany@example.test', 'phone_number' => '+201121212122']);

    gpPost($this, $admin, ['email' => 'hany@example.test', 'phone_number' => '0112121'])
        ->assertStatus(422)
        ->assertJsonPath('errors.phone_number.0', __('phone.phone_unrecognized', [], 'en'));

    expect($existing->fresh()->phone_number)->toBe('+201121212122');
});

it('still saves a guest who holds an old incomplete number, and stamps their contact times', function () {
    [$admin, $hotel] = gpAdmin('EG');
    $guest = Guest::create(['hotel_id' => $hotel->id, 'first_name' => 'Old', 'phone_number' => '+201121212122']);
    DB::table('guests')->where('id', $guest->id)->update(['phone_number' => '0112121']);

    $this->withHeaders(['X-API-KEY' => 'test-api-key'])->actingAs($admin, 'sanctum')
        ->putJson("/api/guest/{$guest->id}", ['first_name' => 'Renamed'])
        ->assertOk();
    $this->withHeaders(['X-API-KEY' => 'test-api-key'])->actingAs($admin, 'sanctum')
        ->putJson("/api/guest/{$guest->id}", ['first_name' => 'Again', 'phone_number' => '0112121'])
        ->assertOk();

    app(GuestContactService::class)->recordInbound($guest->fresh(), null, now());

    $fresh = $guest->fresh();
    expect($fresh->first_name)->toBe('Again')
        ->and($fresh->phone_number)->toBe('0112121')
        ->and($fresh->last_contacted_at)->not->toBeNull();
});

it('completes an old local number the next time the guest is saved', function () {
    [$admin, $hotel] = gpAdmin('EG');
    $guest = Guest::create(['hotel_id' => $hotel->id, 'first_name' => 'Old', 'phone_number' => '+201121212122']);
    DB::table('guests')->where('id', $guest->id)->update(['phone_number' => '01121212122']);

    $this->withHeaders(['X-API-KEY' => 'test-api-key'])->actingAs($admin, 'sanctum')
        ->putJson("/api/guest/{$guest->id}", ['first_name' => 'Renamed'])
        ->assertOk()
        ->assertJsonPath('body.phone_number', '+201121212122');
});

it('saves an edit that sends back the number as it was saved, foreign or not', function () {
    [$admin, $hotel] = gpAdmin('EG');
    $guest = Guest::create(['hotel_id' => $hotel->id, 'first_name' => 'Jonas', 'phone_number' => '+49 1512 3456789']);

    $this->withHeaders(['X-API-KEY' => 'test-api-key'])->actingAs($admin, 'sanctum')
        ->putJson("/api/guest/{$guest->id}", ['first_name' => 'Jonas B', 'phone_number' => '+4915123456789'])
        ->assertOk()
        ->assertJsonPath('body.phone_number', '+4915123456789');

    expect($guest->fresh()->first_name)->toBe('Jonas B');
});
