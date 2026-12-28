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

it('records a super admin\'s sign-in, sign-out and wrong password as platform events (spec 054)', function () {
    $super = imSuperAdmin();
    $super->forceFill(['password' => 'Right-password-1!'])->save();

    $wrong = sirPost($this, '/api/login', ['email' => $super->email, 'password' => 'Wrong-password-1!'])->assertStatus(401);
    $unknown = sirPost($this, '/api/login', ['email' => 'nobody@example.com', 'password' => 'Wrong-password-1!'])->assertStatus(401);
    $token = sirPost($this, '/api/login', ['email' => $super->email, 'password' => 'Right-password-1!'])->assertOk()->json('body.token');
    sirPost($this, '/api/logout', [], $token)->assertOk();

    $rows = EventLog::withoutGlobalScope('hotel')->where('subject_id', $super->id)->get();

    expect($wrong->json())->toBe($unknown->json())
        ->and(sirLog())->toBe([
            ['user.sign_in_failed', 'failed', 'password', null],
            ['user.signed_in', 'succeeded', null, $super->id],
            ['user.signed_out', 'succeeded', null, $super->id],
        ])
        ->and($rows->every(fn (EventLog $row) => $row->is_platform && $row->hotel_id === null))->toBeTrue()
        ->and($rows->toJson())->not->toContain('Wrong-password-1!');
});

it('records a super admin\'s wrong second step as a platform event', function () {
    $super = imSuperAdmin();
    $secret = app(Google2FA::class)->generateSecretKey();
    $super->forceFill(['password' => 'Right-password-1!', 'two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
    EventLog::withoutGlobalScope('hotel')->getQuery()->delete();

    $challenge = sirPost($this, '/api/login', ['email' => $super->email, 'password' => 'Right-password-1!'])->assertOk()->json('body.challenge');
    sirPost($this, '/api/login/two-factor', ['challenge' => $challenge, 'code' => app(Google2FA::class)->getCurrentOtp($secret) === '000000' ? '111111' : '000000'])->assertStatus(422);

    expect(sirLog())->toBe([['user.sign_in_failed', 'failed', 'two_factor', null]])
        ->and(EventLog::withoutGlobalScope('hotel')->sole()->is_platform)->toBeTrue();
});

it('records no sign-out when a support session ends', function () {
    $token = impersonationTokenFor($this, imSuperAdmin(), cmaAdmin(cmaHotel()));
    sirPost($this, '/api/logout', [], $token)->assertOk();

    expect(EventLog::withoutGlobalScope('hotel')->whereIn('event_type', ['user.signed_in', 'user.signed_out', 'user.sign_in_failed'])->count())->toBe(0);
});

it('signs in even when the entry cannot be written', function (bool $superAdmin) {
    $user = $superAdmin ? imSuperAdmin() : sirUser();
    $user->forceFill(['password' => 'Right-password-1!'])->save();
    EventLog::creating(fn () => throw new RuntimeException('log is down'));

    sirPost($this, '/api/login', ['email' => $user->email, 'password' => 'Right-password-1!'])->assertOk();
})->with(['staff' => false, 'super admin' => true]);
