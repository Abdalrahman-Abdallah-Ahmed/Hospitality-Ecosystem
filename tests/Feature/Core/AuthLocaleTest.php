<?php

use App\Models\User;
use App\Notifications\UserInvitationNotification;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

/*
| Spec 053, US2: signing in, asking for a password link and the emails that
| carry one, in the user's language.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

function alPost($test, string $uri, array $body, string $locale = 'ar')
{
    return $test->withHeaders(['X-Locale' => $locale, ...apiHeaders()])->postJson($uri, $body);
}

it('answers a wrong password in the screen\'s language', function () {
    $user = User::factory()->create();

    alPost($this, '/api/login', ['email' => $user->email, 'password' => 'nope'])
        ->assertStatus(401)
        ->assertJsonPath('message', __('Invalid credentials.', [], 'ar'));
});

it('answers a throttled sign-in and a failed two-factor code in Arabic', function () {
    alPost($this, '/api/login/two-factor', ['challenge' => 'none', 'code' => '000000'])
        ->assertStatus(422)
        ->assertJsonPath('errors.code.0', __('settings.errors.two_factor_failed', [], 'ar'));

    foreach (range(1, 5) as $attempt) {
        alPost($this, '/api/login', ['email' => 'a@example.com', 'password' => 'nope']);
    }

    alPost($this, '/api/login', ['email' => 'a@example.com', 'password' => 'nope'])
        ->assertStatus(429)
        ->assertJsonPath('message', __('Too Many Attempts.', [], 'ar'));
});

it('answers a reset request and a refused reset in Arabic', function () {
    Notification::fake();

    alPost($this, '/api/forgot-password', ['email' => 'nobody@example.com'])
        ->assertOk()
        ->assertJsonPath('message', __('If an account exists for this email, a password reset link has been sent to it.', [], 'ar'));

    $user = User::factory()->create();

    alPost($this, '/api/reset-password', ['token' => 'wrong', 'email' => $user->email, 'password' => 'A-new-Password1!', 'password_confirmation' => 'A-new-Password1!'])
        ->assertStatus(422)
        ->assertJsonPath('message', __('This password reset link is invalid or has expired.', [], 'ar'));
});

it('writes the reset and invitation emails in the user\'s language, whatever the screen', function (string $userLocale, string $screen) {
    Notification::fake();
    $user = User::factory()->create();
    $user->forceFill(['locale' => $userLocale])->save();

    alPost($this, '/api/forgot-password', ['email' => $user->email], $screen)->assertOk();

    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user, $userLocale) {
        app()->setLocale($userLocale);
        $mail = $notification->toMail($user);

        return $mail->subject === __('Reset your password', [], $userLocale)
            && str_ends_with($mail->actionUrl, "&lang={$userLocale}");
    });

    app()->setLocale($userLocale);
    $invitation = (new UserInvitationNotification(Password::broker('invitations')->createToken($user)))->toMail($user);

    expect($invitation->subject)->toBe(__('Set your password for :app', ['app' => config('app.name')], $userLocale))
        ->and($invitation->actionUrl)->toEndWith("&lang={$userLocale}");

    if ($userLocale === 'ar') {
        expect((string) $invitation->render())->toContain('dir="rtl"')->toContain('lang="ar"')
            ->not->toContain('Regards')->not->toContain('All rights reserved');
    } else {
        expect((string) $invitation->render())->toContain('dir="ltr"')->toContain('Regards');
    }
})->with([
    'Arabic user, English screen' => ['ar', 'en'],
    'English user, Arabic screen' => ['en', 'ar'],
]);
