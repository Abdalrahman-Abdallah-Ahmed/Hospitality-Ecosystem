<?php

namespace App\Http\Controllers\Auth;

use App\Enums\EventResult;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\Hotel;
use App\Models\User;
use App\Services\Auth\LoginChallenge;
use App\Services\Auth\SessionIssuer;
use App\Services\Auth\TwoFactor;
use App\Services\Superadmin\Impersonation;
use App\Support\Audit\EventLogger;
use App\Support\Impersonation\CurrentImpersonation;
use App\Support\Suspension\HotelAccess;
use App\Support\Suspension\SuspendedResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class AuthenticatedSessionController extends Controller
{
    public function store(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }

        $request->session()->regenerate();

        return redirect('/');
    }

    public function apiLogin(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
            // Spec 039: names the device in the user's session list.
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        // For this request only: a token API keeps no session (spec 039).
        $guard = Auth::guard('web');

        // Signing in can re-hash the password, which is not a change anyone made.
        if (! EventLogger::withoutRecording(fn () => $guard->once(Arr::only($credentials, ['email', 'password'])))) {
            $this->recordFailedSignIn($guard->getLastAttempted(), 'password');

            return apiResponse(__('Invalid credentials.'), 401);
        }

        $user = $guard->user();

        if ($refusal = $this->refusedAsSuspended($user)) {
            $this->recordFailedSignIn($user, 'suspended', EventResult::REFUSED);

            return $refusal;
        }

        // Two-factor on: the password alone issues no token (spec 039, FR-037).
        if ($user->hasTwoFactor()) {
            return apiResponse(__('Two-factor code required.'), 200, [
                'two_factor_required' => true,
                'challenge' => app(LoginChallenge::class)->issue($user, $credentials['device_name'] ?? null),
            ]);
        }

        return $this->signedIn($user, $request, $credentials['device_name'] ?? null);
    }

    /**
     * The second step of a two-factor login (spec 039, FR-037, FR-043): the
     * challenge from the first, with an authenticator code or a recovery
     * code. Behind throttle:login; a challenge allows five attempts.
     */
    public function apiLoginTwoFactor(Request $request, LoginChallenge $challenges, TwoFactor $twoFactor)
    {
        $validated = $request->validate([
            'challenge' => ['required', 'string'],
            'code' => ['required_without:recovery_code', 'nullable', 'digits:6'],
            'recovery_code' => ['required_without:code', 'nullable', 'string', 'max:64'],
        ]);

        $result = $challenges->attempt($validated['challenge'], function (User $user) use ($twoFactor, $validated): bool {
            $passed = $twoFactor->verify($user, $validated['code'] ?? null, $validated['recovery_code'] ?? null);

            if (! $passed) {
                $this->recordFailedSignIn($user, 'two_factor');
            }

            return $passed;
        });

        if (! $result) {
            throw ValidationException::withMessages(['code' => __('settings.errors.two_factor_failed')]);
        }

        [$user, $deviceName] = $result;

        if ($refusal = $this->refusedAsSuspended($user)) {
            $this->recordFailedSignIn($user, 'suspended', EventResult::REFUSED);

            return $refusal;
        }

        return $this->signedIn($user, $request, $deviceName);
    }

    /**
     * After the password check, so only someone who knows the password
     * learns that the customer is suspended. Sets the in-memory hotel when the
     * default one is suspended; the stored default hotel stays.
     */
    private function refusedAsSuspended(User $user): mixed
    {
        if ($user->isSuperAdmin()) {
            return null;
        }

        $access = HotelAccess::for($user->accessibleHotelIds(), $user);

        if ($scope = $access->refusal()) {
            return SuspendedResponse::make($scope);
        }

        if ($user->hotel_id !== null && $access->removed->has($user->hotel_id)) {
            $user->setRelation('hotel', Hotel::find($access->activeIds[0]));
        }

        return null;
    }

    /**
     * The token and the login body (spec 039): an admin of an account that
     * requires two-factor, not yet enrolled, gets a token that can only enrol.
     */
    private function signedIn(User $user, Request $request, ?string $deviceName)
    {
        $enrolOnly = app(TwoFactor::class)->required($user) && ! $user->hasTwoFactor();
        $token = app(SessionIssuer::class)->issue($user, $request, $deviceName, $enrolOnly);
        $this->recordSignIn($user, 'signed_in', actor: $user);

        return apiResponse(__('Authenticated successfully.'), 200, [
            'token' => $token,
            'token_type' => 'Bearer',
            // staffRole makes the resource include `permissions`, so the client
            // can build its UI without a follow-up GET /api/user.
            'user' => UserResource::make($user->loadMissing(['hotel.setup', 'team', 'staffRole'])),
            ...($enrolOnly ? ['two_factor_setup_required' => true] : []),
        ]);
    }

    public function apiLogout(Request $request, Impersonation $impersonation)
    {
        if ($token = CurrentImpersonation::token()) {
            $impersonation->endCurrent($token);
        } else {
            $request->user()->currentAccessToken()->delete();
            $this->recordSignIn($request->user(), 'signed_out', actor: $request->user());
        }

        return apiResponse(__('Logged out successfully.'));
    }

    private function recordFailedSignIn(?User $user, string $reason, EventResult $result = EventResult::FAILED): void
    {
        $this->recordSignIn($user, 'sign_in_failed', result: $result, reason: $reason);
    }

    /**
     * Written after the response, so an email with an account answers no more
     * slowly than one without, and a failure to record never fails a sign-in.
     * `always`, because deferred work is otherwise skipped on an error answer.
     * A super admin belongs to no hotel, and an unknown email to no one.
     */
    private function recordSignIn(?User $user, string $verb, ?User $actor = null, EventResult $result = EventResult::SUCCEEDED, ?string $reason = null): void
    {
        if (! $user || $user->isSuperAdmin()) {
            return;
        }

        defer(fn () => EventLogger::recordSignIn($user, $verb, $actor, $result, $reason), always: true);
    }

    public function whatsappVerify(Request $request)
    {
        // PHP converts dots in query-string keys to underscores (hub.mode -> hub_mode)
        if ($request->query('hub_mode') === 'subscribe'
            && $request->query('hub_verify_token') === config('services.whatsapp.verify_token')) {
            return response($request->query('hub_challenge'), 200);
        }

        return response('Invalid verify token', 403);
    }

    public function whatsappWebhook(Request $request)
    {
        $signature = $request->header('X-Hub-Signature-256', '');
        $appSecret = config('services.whatsapp.app_secret');

        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), (string) $appSecret);

        if (! $appSecret || ! hash_equals($expected, $signature)) {
            Log::warning('WhatsApp webhook received with invalid signature.');

            return response('Invalid signature', 403);
        }

        Log::info('WhatsApp webhook payload received.', $request->all());

        return response('', 200);
    }
}
