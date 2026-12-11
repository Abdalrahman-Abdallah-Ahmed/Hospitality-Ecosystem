<?php

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\EventLog;
use App\Models\User;
use App\Models\UserDevice;
use App\Notifications\LoginAlertNotification;
use App\Notifications\TwoFactorResetNotification;
use App\Services\Auth\LoginChallenge;
use App\Services\Auth\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;

/*
| Spec 039, User Story 4: change password, sessions, two-factor login,
| the owner's two-factor rule, and login alerts (FR-034 – FR-043;
| quickstart Q24 – Q28).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

/** Sign in through the real endpoint: the login body. */
function secLogin(User $user, string $password = 'password', array $extra = [], string $agent = 'TestAgent/1.0'): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withHeaders([...apiHeaders(), 'User-Agent' => $agent])
        ->postJson('/api/login', ['email' => $user->email, 'password' => $password, ...$extra]);
}

function secCall(string $token, string $method, string $uri, array $payload = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withHeaders([...apiHeaders(), 'Authorization' => "Bearer {$token}"])->json($method, $uri, $payload);
}

/** @return array{0: User, 1: string} a user with two-factor on, and their secret */
function secWithTwoFactor(User $user): array
{
    $token = secLogin($user)->json('body.token');
    $secret = secCall($token, 'POST', '/api/user/two-factor')->assertOk()->json('body.secret');
    $codes = secCall($token, 'POST', '/api/user/two-factor/confirm', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])
        ->assertOk()->json('body.recovery_codes');

    // A code is accepted once per time step; stand in for the next step, so a
    // test can sign in with a current code right after enrolling.
    Cache::forget('two-factor-step:'.$user->getKey());

    return [$user->fresh(), $secret, $codes];
}

it('changes the password only with the current one, and can sign out other sessions (Q24)', function () {
    $user = adminOfHotel(avHotel());
    $other = secLogin($user)->json('body.token');
    $current = secLogin($user)->json('body.token');
    $hash = $user->fresh()->password;

    secCall($current, 'PUT', '/api/user/password', ['current_password' => 'wrong', 'password' => 'N3w-Passw0rd!', 'password_confirmation' => 'N3w-Passw0rd!'])
        ->assertUnprocessable();
    expect($user->fresh()->password)->toBe($hash);

    secCall($current, 'PUT', '/api/user/password', [
        'current_password' => 'password', 'password' => 'N3w-Passw0rd!', 'password_confirmation' => 'N3w-Passw0rd!', 'sign_out_others' => true,
    ])->assertOk();

    expect(Hash::check('N3w-Passw0rd!', $user->fresh()->password))->toBeTrue()
        ->and(EventLog::query()->where('event_type', 'user.password_changed')->count())->toBe(1);
    secCall($other, 'GET', '/api/user')->assertUnauthorized();
    secCall($current, 'GET', '/api/user')->assertOk();
});

it('lists the user\'s own sessions with their device, and ends one or all others (Q25)', function () {
    $user = adminOfHotel(avHotel());
    $first = secLogin($user, extra: ['device_name' => 'Front desk PC'])->json('body.token');
    secLogin($user, agent: 'Phone/2.0');
    $current = secLogin($user, agent: 'Laptop/3.0')->json('body.token');
    $stranger = secLogin(adminOfHotel(avHotel()))->json('body.token');

    $sessions = secCall($current, 'GET', '/api/user/sessions')->assertOk()->json('body');

    expect($sessions)->toHaveCount(3)
        ->and(collect($sessions)->where('current', true)->sole()['user_agent'])->toBe('Laptop/3.0')
        ->and(collect($sessions)->pluck('device_name')->filter()->values()->all())->toBe(['Front desk PC'])
        ->and($sessions[0]['ip_address'])->not->toBeNull();

    $firstId = collect($sessions)->firstWhere('device_name', 'Front desk PC')['id'];
    $strangerId = (string) DB::table('personal_access_tokens')->where('tokenable_id', '!=', $user->id)->value('id');

    secCall($current, 'DELETE', "/api/user/sessions/{$strangerId}")->assertNotFound();
    secCall($current, 'DELETE', '/api/user/sessions/abc')->assertNotFound();
    secCall($current, 'DELETE', "/api/user/sessions/{$firstId}")->assertOk();
    secCall($first, 'GET', '/api/user')->assertUnauthorized();

    secCall($current, 'DELETE', '/api/user/sessions')->assertOk()->assertJsonPath('body.revoked', 1);
    secCall($current, 'GET', '/api/user')->assertOk();
    secCall($stranger, 'GET', '/api/user')->assertOk();
});

it('asks for a second step once two-factor is on, and uses a recovery code once (Q26)', function () {
    [$user, $secret, $codes] = secWithTwoFactor(adminOfHotel(avHotel()));

    expect($codes)->toHaveCount(8)
        ->and($user->getRawOriginal('two_factor_secret'))->not->toBe($secret);

    $first = secLogin($user)->assertOk()->assertJsonPath('body.two_factor_required', true);
    expect($first->json('body.token'))->toBeNull();

    $code = app(Google2FA::class)->getCurrentOtp($secret);
    $this->withHeaders(apiHeaders())->postJson('/api/login/two-factor', [
        'challenge' => $first->json('body.challenge'), 'code' => $code,
    ])->assertOk()->assertJsonStructure(['body' => ['token', 'user']]);

    // The same code is not accepted twice, even on a new challenge.
    $this->withHeaders(apiHeaders())->postJson('/api/login/two-factor', [
        'challenge' => secLogin($user)->json('body.challenge'), 'code' => $code,
    ])->assertUnprocessable();

    $challenge = secLogin($user)->json('body.challenge');
    $this->withHeaders(apiHeaders())->postJson('/api/login/two-factor', ['challenge' => $challenge, 'recovery_code' => $codes[0]])->assertOk();

    $challenge = secLogin($user)->json('body.challenge');
    $this->withHeaders(apiHeaders())->postJson('/api/login/two-factor', ['challenge' => $challenge, 'recovery_code' => $codes[0]])->assertUnprocessable();
});

it('gives a challenge five tries and five minutes, behind the login rate limit (FR-043)', function () {
    [$user, $secret] = secWithTwoFactor(adminOfHotel(avHotel()));
    $challenges = app(LoginChallenge::class);
    $right = fn (User $u) => app(TwoFactor::class)->verify($u, app(Google2FA::class)->getCurrentOtp($secret), null);

    $challenge = $challenges->issue($user, null);
    foreach (range(1, 5) as $i) {
        expect($challenges->attempt($challenge, fn () => false))->toBeNull();
    }
    expect($challenges->attempt($challenge, $right))->toBeNull();

    $late = $challenges->issue($user, null);
    $this->travel(6)->minutes();
    expect($challenges->attempt($late, $right))->toBeNull();

    // Over HTTP, wrong codes soon meet the same limit as wrong passwords.
    $this->travel(2)->minutes();
    $challenge = secLogin($user)->json('body.challenge');
    $statuses = collect(range(1, 8))->map(fn () => $this->withHeaders(apiHeaders())
        ->postJson('/api/login/two-factor', ['challenge' => $challenge, 'code' => '000000'])->status());

    expect($statuses->first())->toBe(422)->and($statuses->last())->toBe(429);
});

it('holds every admin, the owner too, to the owner\'s two-factor rule (Q27)', function () {
    [$owner, $hotel] = hsOwner('Secure Hotel');
    $admin = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $hotel->id]);
    $employee = fdEmployee($hotel, [Permission::RESERVATIONS_VIEW]);

    spRequest($this, $owner, 'PATCH', '/api/settings/account/security', ['values' => ['require_two_factor_for_admins' => true]])->assertOk();

    $login = secLogin($admin)->assertOk()->assertJsonPath('body.two_factor_setup_required', true);
    $limited = $login->json('body.token');

    secCall($limited, 'GET', '/api/reservation')->assertForbidden()->assertJsonPath('body.code', 'two_factor_enrollment_required');
    secCall($limited, 'GET', '/api/user')->assertOk();

    $secret = secCall($limited, 'POST', '/api/user/two-factor')->assertOk()->json('body.secret');
    $full = secCall($limited, 'POST', '/api/user/two-factor/confirm', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])
        ->assertOk()->json('body.token');

    secCall($full, 'GET', '/api/reservation')->assertOk();
    secCall($limited, 'GET', '/api/user')->assertUnauthorized();

    // Turning it off is refused while the rule stands.
    secCall($full, 'DELETE', '/api/user/two-factor', ['password' => 'password'])->assertStatus(409);

    secLogin($owner, 'Password123!')->assertJsonPath('body.two_factor_setup_required', true);
    expect(secLogin($employee)->json('body.two_factor_setup_required'))->toBeNull();
});

it('holds sessions opened before the two-factor rule applied to it', function () {
    [$owner, $hotel] = hsOwner('Late Rule Hotel');
    $admin = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $hotel->id]);
    [$enrolled] = secWithTwoFactor(User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $hotel->id]));
    $employee = fdEmployee($hotel, [Permission::RESERVATIONS_VIEW]);
    $before = secLogin($admin)->assertOk()->json('body.token');
    $enrolledToken = $enrolled->createToken('api')->plainTextToken;
    $employeeToken = secLogin($employee)->json('body.token');

    spRequest($this, $owner, 'PATCH', '/api/settings/account/security', ['values' => ['require_two_factor_for_admins' => true]])->assertOk();

    secCall($before, 'GET', '/api/reservation')->assertForbidden()->assertJsonPath('body.code', 'two_factor_enrollment_required');
    secCall($before, 'GET', '/api/user')->assertOk();
    secCall($enrolledToken, 'GET', '/api/reservation')->assertOk();
    secCall($employeeToken, 'GET', '/api/reservation')->assertOk();

    $secret = secCall($before, 'POST', '/api/user/two-factor')->assertOk()->json('body.secret');
    $full = secCall($before, 'POST', '/api/user/two-factor/confirm', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])
        ->assertOk()->json('body.token');
    secCall($full, 'GET', '/api/reservation')->assertOk();

    // A reset while the rule stands holds the admin to it again.
    spRequest($this, $owner, 'DELETE', "/api/users/{$admin->id}/two-factor")->assertOk();
    secCall($full, 'GET', '/api/reservation')->assertForbidden()->assertJsonPath('body.code', 'two_factor_enrollment_required');
});

it('lets whoever may edit a user reset their two-factor (FR-039)', function () {
    [$owner, $hotel] = hsOwner('Reset Hotel');
    $admin = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $hotel->id]);
    $otherAdmin = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $hotel->id]);
    $employee = fdEmployee($hotel, []);
    [$employee] = secWithTwoFactor($employee);
    [$otherAdmin] = secWithTwoFactor($otherAdmin);

    spRequest($this, $admin, 'DELETE', "/api/users/{$employee->id}/two-factor")->assertOk();
    expect($employee->fresh()->hasTwoFactor())->toBeFalse();
    Notification::assertSentTo($employee, TwoFactorResetNotification::class);

    spRequest($this, $admin, 'DELETE', "/api/users/{$otherAdmin->id}/two-factor")->assertForbidden();
    spRequest($this, $owner, 'DELETE', "/api/users/{$otherAdmin->id}/two-factor")->assertOk();

    // Your own goes through DELETE /user/two-factor, with your password.
    [$admin] = secWithTwoFactor($admin);
    spRequest($this, $admin, 'DELETE', "/api/users/{$admin->id}/two-factor")->assertForbidden();
    expect($admin->fresh()->hasTwoFactor())->toBeTrue();

    expect(EventLog::query()->where('event_type', 'user.two_factor_reset')->count())->toBe(2);
});

it('alerts the user of a sign-in from a new device, not their first nor a known one (Q28)', function () {
    $user = adminOfHotel(avHotel());
    $user->forceFill(['quiet_hours_start' => '00:00', 'quiet_hours_end' => '23:59'])->save();

    secLogin($user, agent: 'Laptop/1.0');
    Notification::assertNothingSentTo($user);

    secLogin($user, agent: 'Laptop/1.0');
    Notification::assertNothingSentTo($user);

    secLogin($user, agent: 'Phone/9.0');
    Notification::assertSentTo($user, LoginAlertNotification::class, fn ($n, array $channels) => $channels === ['mail']);

    expect(UserDevice::query()->where('user_id', $user->id)->count())->toBe(2);
});
