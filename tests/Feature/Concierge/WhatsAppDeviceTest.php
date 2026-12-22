<?php

use App\Enums\UserRole;
use App\Models\EventLog;
use App\Models\Hotel;
use App\Models\User;
use App\Models\WhatsAppDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

/**
 * @return array{0: User, 1: Hotel}
 */
function whatsappDeviceOwner(array $overrides = []): array
{
    $user = User::factory()->create($overrides);
    $hotel = Hotel::create([
        'name' => 'Demo Hotel',
        'slug' => 'demo-hotel-'.uniqid(),
        'currency' => 'USD',
    ]);
    $user->update(['hotel_id' => $hotel->id]);

    return [$user->fresh(), $hotel];
}

function pairWith(string $token, string $waUserId = 'EG.1586110233134033'): array
{
    return [
        'phone_number' => '201151793758',
        'wa_user_id' => $waUserId,
        'token' => $token,
    ];
}

// connect

it('creates an expiring whatsapp pairing code for an authenticated user', function () {
    $user = User::factory()->create();

    $response = $this->withHeader('X-API-KEY', 'test-api-key')
        ->actingAs($user, 'sanctum')
        ->postJson('/api/connect');

    $response->assertOk()
        ->assertJsonPath('message', 'WhatsApp device token created successfully.')
        ->assertJsonPath('code', 200);

    expect($response->json('body.token'))->toBeString()->not->toBe('');

    $code = PersonalAccessToken::findToken($response->json('body.token'));
    expect($code->name)->toBe(WhatsAppDevice::PAIRING_TOKEN_NAME)
        ->and($code->expires_at->isFuture())->toBeTrue()
        ->and($code->expires_at->lessThanOrEqualTo(now()->addMinutes(15)))->toBeTrue();
});

it('does not accept a pairing code as an api credential', function () {
    [$user] = whatsappDeviceOwner();

    $this->withHeader('X-API-KEY', 'test-api-key')
        ->withToken(pairingCodeFor($user))
        ->getJson('/api/user')
        ->assertUnauthorized();

    // The same user's login token still works, so the 401 above is the
    // pairing-code refusal and not a broken request.
    $this->withHeader('X-API-KEY', 'test-api-key')
        ->withToken($user->createToken('api-token')->plainTextToken)
        ->getJson('/api/user')
        ->assertOk();
});

// pair

it('pairs a whatsapp device for a user identified by a request-body token', function () {
    [$user, $hotel] = whatsappDeviceOwner();
    $token = pairingCodeFor($user);

    $response = $this->withHeader('X-API-KEY', 'test-api-key')
        ->postJson('/api/pair', pairWith($token));

    $response->assertStatus(200)
        ->assertJsonPath('message', 'WhatsApp device paired successfully.')
        ->assertJsonPath('code', 200)
        ->assertJsonPath('body.user_id', $user->id)
        ->assertJsonPath('body.hotel_id', $hotel->id)
        ->assertJsonPath('body.phone_number', '201151793758')
        ->assertJsonPath('body.wa_user_id', 'EG.1586110233134033')
        ->assertJsonPath('body.status', 'active');

    expect(WhatsAppDevice::where('user_id', $user->id)->exists())->toBeTrue();
});

it('revokes the pairing code once it has been redeemed', function () {
    [$user] = whatsappDeviceOwner();
    $token = pairingCodeFor($user);

    $this->withHeader('X-API-KEY', 'test-api-key')
        ->postJson('/api/pair', pairWith($token))
        ->assertOk();

    expect(PersonalAccessToken::findToken($token))->toBeNull();

    $this->withHeader('X-API-KEY', 'test-api-key')
        ->postJson('/api/pair', pairWith($token, 'EG.9999999999999999'))
        ->assertStatus(201)
        ->assertJsonPath('message', 'Invalid token.');
});

it('rejects pairing when the token is invalid', function () {
    $response = $this->withHeader('X-API-KEY', 'test-api-key')
        ->postJson('/api/pair', pairWith('invalid-token'));

    $response->assertStatus(201)
        ->assertJsonPath('message', 'Invalid token.')
        ->assertJsonPath('code', 201)
        ->assertJsonPath('body', null);
});

it('rejects pairing with an expired code', function () {
    [$user] = whatsappDeviceOwner();

    $this->withHeader('X-API-KEY', 'test-api-key')
        ->postJson('/api/pair', pairWith(pairingCodeFor($user, now()->subMinute())))
        ->assertStatus(201)
        ->assertJsonPath('message', 'Invalid token.');

    expect(WhatsAppDevice::count())->toBe(0);
});

it('rejects pairing with a login token instead of a pairing code', function () {
    [$user] = whatsappDeviceOwner();

    $this->withHeader('X-API-KEY', 'test-api-key')
        ->postJson('/api/pair', pairWith($user->createToken('api-token')->plainTextToken))
        ->assertStatus(201)
        ->assertJsonPath('message', 'Invalid token.');

    expect(WhatsAppDevice::count())->toBe(0);
});

it('rejects pairing when the token owner has no hotel', function () {
    $user = User::factory()->create();

    $response = $this->withHeader('X-API-KEY', 'test-api-key')
        ->postJson('/api/pair', pairWith(pairingCodeFor($user)));

    $response->assertStatus(202)
        ->assertJsonPath('message', 'User is not associated with any hotel.')
        ->assertJsonPath('code', 202)
        ->assertJsonPath('body', null);
});

it('fills an empty profile phone with the paired number', function () {
    [$user] = whatsappDeviceOwner(['phone_number' => null]);

    $this->withHeader('X-API-KEY', 'test-api-key')
        ->postJson('/api/pair', pairWith(pairingCodeFor($user)))
        ->assertOk();

    expect($user->fresh()->phone_number)->toBe('+201151793758');
});

it('keeps an existing profile phone when pairing a different number', function () {
    [$user] = whatsappDeviceOwner(['phone_number' => '+201000000000']);

    $this->withHeader('X-API-KEY', 'test-api-key')
        ->postJson('/api/pair', pairWith(pairingCodeFor($user)))
        ->assertOk();

    expect($user->fresh()->phone_number)->toBe('+201000000000');
});

it('still pairs, leaving the profile phone empty, when another user holds the number', function () {
    User::factory()->create(['phone_number' => '+20 115 179 3758']);
    [$user] = whatsappDeviceOwner(['phone_number' => null]);

    $this->withHeader('X-API-KEY', 'test-api-key')
        ->postJson('/api/pair', pairWith(pairingCodeFor($user)))
        ->assertOk()
        ->assertJsonPath('message', 'WhatsApp device paired successfully.');

    expect($user->fresh()->phone_number)->toBeNull()
        ->and(WhatsAppDevice::where('user_id', $user->id)->exists())->toBeTrue();
});

it('rejects pairing when the user already has a paired whatsapp device', function () {
    [$user, $hotel] = whatsappDeviceOwner();
    $token = pairingCodeFor($user);

    WhatsAppDevice::create([
        'user_id' => $user->id,
        'phone_number' => '201151793758',
        'hotel_id' => $hotel->id,
        'wa_user_id' => 'EG.1586110233134033',
        'status' => 'active',
    ]);

    $response = $this->withHeader('X-API-KEY', 'test-api-key')
        ->postJson('/api/pair', [
            'phone_number' => '201199999999',
            'wa_user_id' => 'EG.9999999999999999',
            'token' => $token,
        ]);

    $response->assertStatus(203)
        ->assertJsonPath('message', 'User already has a paired WhatsApp device.')
        ->assertJsonPath('code', 203)
        ->assertJsonPath('body', null);

    expect(WhatsAppDevice::count())->toBe(1);
});

it('stores a paired device phone number as digits only, however it was typed', function () {
    [$user] = whatsappDeviceOwner();

    $this->withHeader('X-API-KEY', 'test-api-key')
        ->postJson('/api/pair', [...pairWith(pairingCodeFor($user)), 'phone_number' => '+20 115-179-3758'])
        ->assertOk()
        ->assertJsonPath('body.phone_number', '201151793758');
});

// check-paired

it('accepts a number typed with a plus and spaces on check-paired', function () {
    [$user, $hotel] = whatsappDeviceOwner();
    WhatsAppDevice::create([
        'user_id' => $user->id,
        'phone_number' => '201151793758',
        'hotel_id' => $hotel->id,
        'wa_user_id' => 'EG.1586110233134033',
        'status' => 'active',
    ]);

    $this->withHeader('X-API-KEY', 'test-api-key')
        ->actingAs($user, 'sanctum')
        ->getJson('/api/check-paired?'.http_build_query(['phone_number' => '+20 115 179 3758']))
        ->assertStatus(200)
        ->assertJsonPath('body.paired', true);
});

it('finds a user whose number was saved with a plus when check-paired is sent digits', function () {
    [$caller, $hotel] = whatsappDeviceOwner();
    $admin = User::factory()->role(UserRole::ADMIN)->create([
        'phone_number' => '+201151793758',
        'hotel_id' => $hotel->id,
    ]);

    $this->withHeader('X-API-KEY', 'test-api-key')
        ->actingAs($caller, 'sanctum')
        ->getJson('/api/check-paired?phone_number=201151793758')
        ->assertStatus(201)
        ->assertJsonPath('body.user_name', $admin->name);
});

it('rejects a check-paired number that cannot be a full phone number', function (string $phoneNumber) {
    [$user] = whatsappDeviceOwner();

    $this->withHeader('X-API-KEY', 'test-api-key')
        ->actingAs($user, 'sanctum')
        ->getJson('/api/check-paired?'.http_build_query(['phone_number' => $phoneNumber]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['phone_number']);
})->with([
    'no digits' => ['not a number'],
    'too short' => ['+20 115'],
    'too long' => ['+20 1151 7937 5812 34'],
]);

it('requires authentication for check-paired', function () {
    $this->withHeader('X-API-KEY', 'test-api-key')
        ->getJson('/api/check-paired?phone_number=201151793758')
        ->assertUnauthorized();
});

it('reports an active paired device for check-paired', function () {
    [$user, $hotel] = whatsappDeviceOwner();
    WhatsAppDevice::create([
        'user_id' => $user->id,
        'phone_number' => '201151793758',
        'hotel_id' => $hotel->id,
        'wa_user_id' => 'EG.1586110233134033',
        'status' => 'active',
    ]);

    $response = $this->withHeader('X-API-KEY', 'test-api-key')
        ->actingAs($user, 'sanctum')
        ->getJson('/api/check-paired?phone_number=201151793758');

    $response->assertStatus(200)
        ->assertJsonPath('message', 'User has a paired WhatsApp device.')
        ->assertJsonPath('body.paired', true)
        ->assertJsonPath('body.device.phone_number', '201151793758');
});

it('reports a paired but inactive device for check-paired', function () {
    [$user, $hotel] = whatsappDeviceOwner();
    WhatsAppDevice::create([
        'user_id' => $user->id,
        'phone_number' => '201151793758',
        'hotel_id' => $hotel->id,
        'wa_user_id' => 'EG.1586110233134033',
        'status' => 'pending',
    ]);

    $response = $this->withHeader('X-API-KEY', 'test-api-key')
        ->actingAs($user, 'sanctum')
        ->getJson('/api/check-paired?phone_number=201151793758');

    $response->assertStatus(202)
        ->assertJsonPath('message', 'User has a paired WhatsApp device, but it is not active.')
        ->assertJsonPath('body.paired', true);
});

it('reports not paired for an unpaired phone number in the caller own hotel', function () {
    [$caller, $hotel] = whatsappDeviceOwner();
    $admin = User::factory()->role(UserRole::ADMIN)->create([
        'phone_number' => '+201151793758',
        'hotel_id' => $hotel->id,
    ]);

    $response = $this->withHeader('X-API-KEY', 'test-api-key')
        ->actingAs($caller, 'sanctum')
        ->getJson('/api/check-paired?phone_number=201151793758');

    $response->assertStatus(201)
        ->assertJsonPath('message', 'User not paired.')
        ->assertJsonPath('body.paired', false)
        ->assertJsonPath('body.user_name', $admin->name);
});

it('does not reveal a user or device belonging to another hotel via check-paired', function () {
    [$caller] = whatsappDeviceOwner();
    [$stranger, $otherHotel] = whatsappDeviceOwner(['phone_number' => '+201151793758']);
    WhatsAppDevice::create([
        'user_id' => $stranger->id,
        'phone_number' => '201151793758',
        'hotel_id' => $otherHotel->id,
        'wa_user_id' => 'EG.1586110233134033',
        'status' => 'active',
    ]);

    $response = $this->withHeader('X-API-KEY', 'test-api-key')
        ->actingAs($caller, 'sanctum')
        ->getJson('/api/check-paired?phone_number=201151793758');

    $response->assertStatus(201)
        ->assertJsonPath('body.paired', false)
        ->assertJsonPath('body.user_name', null)
        ->assertJsonPath('body.user_role', null);
});

// The signed-in user's own device

it('reports the signed-in user\'s own device', function (string $status) {
    [$user, $hotel] = whatsappDeviceOwner();
    WhatsAppDevice::create(['user_id' => $user->id, 'phone_number' => '201151793758', 'hotel_id' => $hotel->id, 'wa_user_id' => 'wa-own', 'status' => $status]);

    spRequest($this, $user, 'GET', '/api/whatsapp-device')
        ->assertOk()
        ->assertJsonPath('body.paired', true)
        ->assertJsonPath('body.device.phone_number', '201151793758')
        ->assertJsonPath('body.device.status', $status);
})->with(['active', 'inactive']);

it('reports no device when the user has none, whatever a colleague has', function () {
    [$user, $hotel] = whatsappDeviceOwner();
    $colleague = User::factory()->create(['hotel_id' => $hotel->id]);
    WhatsAppDevice::create(['user_id' => $colleague->id, 'phone_number' => '201151793759', 'hotel_id' => $hotel->id, 'wa_user_id' => 'wa-other', 'status' => 'active']);

    spRequest($this, $user, 'GET', '/api/whatsapp-device')
        ->assertOk()
        ->assertJsonPath('body.paired', false)
        ->assertJsonPath('body.device', null);
});

it('needs a login', function () {
    $this->withHeader('X-API-KEY', 'test-api-key')->getJson('/api/whatsapp-device')->assertUnauthorized();
});

it('finds the device of a home hotel the request is not working in', function () {
    [, $a, $b] = spAccount();
    $admin = spUser($a, [$b]);
    WhatsAppDevice::create(['user_id' => $admin->id, 'phone_number' => '201151793760', 'hotel_id' => $a->id, 'wa_user_id' => 'wa-home', 'status' => 'active']);

    spRequest($this, $admin, 'GET', '/api/whatsapp-device', headers: ['X-Hotel-Id' => $b->id])
        ->assertOk()
        ->assertJsonPath('body.paired', true);

    // A stale choice must not stop the settings screen.
    spRequest($this, $admin, 'GET', '/api/whatsapp-device', headers: ['X-Hotel-Id' => (string) Str::uuid()])
        ->assertOk()
        ->assertJsonPath('body.paired', true);
});

it('still reports the device when the user\'s default hotel is suspended and they have another', function () {
    [, $a, $b] = spAccount();
    $admin = spUser($a, [$b]);
    WhatsAppDevice::create(['user_id' => $admin->id, 'phone_number' => '201151793761', 'hotel_id' => $a->id, 'wa_user_id' => 'wa-suspended', 'status' => 'active']);
    spSuspend($a);

    spRequest($this, $admin, 'GET', '/api/whatsapp-device')
        ->assertOk()
        ->assertJsonPath('body.paired', true);
});

it('only ever unpairs the caller\'s own device', function () {
    [$user, $hotel] = whatsappDeviceOwner();
    $colleague = User::factory()->create(['hotel_id' => $hotel->id]);
    $own = WhatsAppDevice::create(['user_id' => $user->id, 'phone_number' => '201151793762', 'hotel_id' => $hotel->id, 'wa_user_id' => 'wa-mine', 'status' => 'active']);
    $theirs = WhatsAppDevice::create(['user_id' => $colleague->id, 'phone_number' => '201151793763', 'hotel_id' => $hotel->id, 'wa_user_id' => 'wa-theirs', 'status' => 'active']);

    spRequest($this, $user, 'DELETE', '/api/whatsapp-device')
        ->assertOk()
        ->assertJsonPath('body.paired', false)
        ->assertJsonPath('body.device', null);

    expect(WhatsAppDevice::withoutGlobalScopes()->find($own->id))->toBeNull()
        ->and(WhatsAppDevice::withoutGlobalScopes()->find($theirs->id))->not->toBeNull();

    $event = EventLog::withoutGlobalScopes()->where('event_type', 'user.whatsapp_device_unpaired')->sole();

    expect($event->subject_id)->toBe($user->id)
        ->and($event->actor_id)->toBe($user->id)
        ->and($event->hotel_id)->toBe($hotel->id)
        ->and($event->context['device_id'])->toBe($own->id);
});

it('keeps login tokens and voids unredeemed pairing codes when unpairing', function () {
    [$user, $hotel] = whatsappDeviceOwner();
    WhatsAppDevice::create(['user_id' => $user->id, 'phone_number' => '201151793764', 'hotel_id' => $hotel->id, 'wa_user_id' => 'wa-codes', 'status' => 'active']);
    $code = pairingCodeFor($user);

    spRequest($this, $user, 'DELETE', '/api/whatsapp-device')->assertOk();

    expect(PersonalAccessToken::findToken($code))->toBeNull()
        ->and($user->tokens()->where('name', '!=', WhatsAppDevice::PAIRING_TOKEN_NAME)->count())->toBeGreaterThan(0);
});

it('can pair again after unpairing, and answers the same with nothing to unpair', function () {
    [$user, $hotel] = whatsappDeviceOwner();
    WhatsAppDevice::create(['user_id' => $user->id, 'phone_number' => '201151793765', 'hotel_id' => $hotel->id, 'wa_user_id' => 'wa-again', 'status' => 'active']);

    spRequest($this, $user, 'DELETE', '/api/whatsapp-device')->assertOk();
    spRequest($this, $user, 'DELETE', '/api/whatsapp-device')->assertOk()->assertJsonPath('body.paired', false);

    expect(EventLog::withoutGlobalScopes()->where('event_type', 'user.whatsapp_device_unpaired')->count())->toBe(1);

    app('auth')->forgetGuards();

    $this->withHeader('X-API-KEY', 'test-api-key')->postJson('/api/pair', [
        'token' => pairingCodeFor($user),
        'phone_number' => '201151793766',
        'wa_user_id' => 'wa-new',
    ])->assertOk();
});

it('unpairs a device in a home hotel the request is not working in', function () {
    [, $a, $b] = spAccount();
    $admin = spUser($a, [$b]);
    WhatsAppDevice::create(['user_id' => $admin->id, 'phone_number' => '201151793767', 'hotel_id' => $a->id, 'wa_user_id' => 'wa-away', 'status' => 'active']);

    spRequest($this, $admin, 'DELETE', '/api/whatsapp-device', headers: ['X-Hotel-Id' => $b->id])->assertOk();

    expect(WhatsAppDevice::withoutGlobalScopes()->where('user_id', $admin->id)->exists())->toBeFalse();
});

it('pairs a number the phone library calls invalid, leaving the profile phone empty (spec 047)', function () {
    [$user, $hotel] = whatsappDeviceOwner(['phone_number' => null]);
    $token = $user->createToken(WhatsAppDevice::PAIRING_TOKEN_NAME, expiresAt: now()->addMinutes(10))->plainTextToken;

    // The form WhatsApp uses for some Mexican mobiles: it parses as invalid.
    $this->withHeader('X-API-KEY', 'test-api-key')
        ->postJson('/api/pair', ['phone_number' => '5215512345678', 'wa_user_id' => 'MX.1', 'token' => $token])
        ->assertOk();

    expect(WhatsAppDevice::where('user_id', $user->id)->value('phone_number'))->toBe('5215512345678')
        ->and($user->fresh()->phone_number)->toBeNull();
});

it('finds a device by a local number in the caller\'s hotel country (spec 047)', function () {
    [$caller, $hotel] = whatsappDeviceOwner();
    $hotel->update(['country_code' => 'EG']);
    WhatsAppDevice::create(['user_id' => $caller->id, 'phone_number' => '201151793758', 'hotel_id' => $hotel->id, 'wa_user_id' => 'wa-local', 'status' => 'active']);

    $this->withHeader('X-API-KEY', 'test-api-key')->actingAs($caller, 'sanctum')
        ->getJson('/api/check-paired?phone_number=01151793758')
        ->assertOk()
        ->assertJsonPath('body.paired', true);
});
