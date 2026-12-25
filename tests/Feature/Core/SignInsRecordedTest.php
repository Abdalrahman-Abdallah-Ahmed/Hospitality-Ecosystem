<?php

use App\Models\EventLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;

/*
 * Spec 050, FR-015a: who signed in and out, and failed attempts on a real
 * account, never with the password or code tried.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

function sirUser(): User
{
    $user = cmaAdmin(cmaHotel());
    $user->forceFill(['password' => 'Right-password-1!'])->save();
    EventLog::withoutGlobalScope('hotel')->getQuery()->delete();

    return $user;
}

function sirPost($test, string $uri, array $payload = [], ?string $token = null)
{
    app('auth')->forgetGuards();

    return $test->withHeaders(['X-API-KEY' => 'test-api-key', ...($token ? ['Authorization' => 'Bearer '.$token] : [])])->postJson($uri, $payload);
}

function sirLog(): array
{
    return EventLog::withoutGlobalScope('hotel')->orderBy('occurred_at')->orderBy('id')->get()
        ->map(fn (EventLog $e) => [$e->event_type, $e->result->value, $e->reason, $e->actor_id])->all();
}

it('records a sign-in and a sign-out in the user\'s home hotel', function () {
    $user = sirUser();

    $token = sirPost($this, '/api/login', ['email' => $user->email, 'password' => 'Right-password-1!'])->assertOk()->json('body.token');
    sirPost($this, '/api/logout', [], $token)->assertOk();

    expect(sirLog())->toBe([
        ['user.signed_in', 'succeeded', null, $user->id],
        ['user.signed_out', 'succeeded', null, $user->id],
    ])->and(EventLog::withoutGlobalScope('hotel')->pluck('hotel_id')->unique()->all())->toBe([$user->hotel_id]);
});

it('records a wrong password with no actor and without the password, and answers as before', function () {
    $user = sirUser();

    sirPost($this, '/api/login', ['email' => $user->email, 'password' => 'Wrong-guess-9!'])
        ->assertUnauthorized()->assertJsonPath('message', 'Invalid credentials.');

    $entry = EventLog::withoutGlobalScope('hotel')->sole();

    expect(sirLog())->toBe([['user.sign_in_failed', 'failed', 'password', null]])
        ->and($entry->subject_id)->toBe($user->id)
        ->and($entry->actor_kind->value)->toBe('user')
        ->and(json_encode($entry->getAttributes()))->not->toContain('Wrong-guess-9!');
});

it('records nothing for an unknown email', function () {
    sirUser();

    sirPost($this, '/api/login', ['email' => 'nobody@example.test', 'password' => 'whatever-1!'])->assertUnauthorized();

    expect(sirLog())->toBe([]);
});

it('records a suspended sign-in as refused', function () {
    $user = sirUser();
    $user->hotel->forceFill(['suspended_at' => now()])->save();

    sirPost($this, '/api/login', ['email' => $user->email, 'password' => 'Right-password-1!'])->assertForbidden();

    expect(sirLog())->toBe([['user.sign_in_failed', 'refused', 'suspended', null]]);
});

it('records the second step: a wrong code, then the sign-in', function () {
    $user = sirUser();
    $secret = app(Google2FA::class)->generateSecretKey();
    $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();

    $challenge = sirPost($this, '/api/login', ['email' => $user->email, 'password' => 'Right-password-1!'])->assertOk()->json('body.challenge');

    expect(sirLog())->toBe([]);

    $right = app(Google2FA::class)->getCurrentOtp($secret);
    $wrong = $right === '000000' ? '111111' : '000000';

    sirPost($this, '/api/login/two-factor', ['challenge' => $challenge, 'code' => $wrong])->assertStatus(422);
    sirPost($this, '/api/login/two-factor', ['challenge' => $challenge, 'code' => $right])->assertOk();

    expect(sirLog())->toBe([
        ['user.sign_in_failed', 'failed', 'two_factor', null],
        ['user.signed_in', 'succeeded', null, $user->id],
    ])->and(json_encode(EventLog::withoutGlobalScope('hotel')->get()->map->getAttributes()))->not->toContain($right);
});

it('records nothing for a challenge that names no one', function () {
    sirUser();

    sirPost($this, '/api/login/two-factor', ['challenge' => 'expired', 'code' => '123456'])->assertStatus(422);

    expect(sirLog())->toBe([]);
});

it('records no sign-in or sign-out of a super admin, or for a session ending', function () {
    $super = imSuperAdmin();
    $super->forceFill(['password' => 'Right-password-1!'])->save();

    sirPost($this, '/api/login', ['email' => $super->email, 'password' => 'Right-password-1!'])->assertOk();
    $token = impersonationTokenFor($this, $super, cmaAdmin(cmaHotel()));
    sirPost($this, '/api/logout', [], $token)->assertOk();

    expect(EventLog::withoutGlobalScope('hotel')->whereIn('event_type', ['user.signed_in', 'user.signed_out', 'user.sign_in_failed'])->count())->toBe(0);
});

it('signs in even when the entry cannot be written', function () {
    $user = sirUser();
    EventLog::creating(fn () => throw new RuntimeException('log is down'));

    sirPost($this, '/api/login', ['email' => $user->email, 'password' => 'Right-password-1!'])->assertOk();
});
