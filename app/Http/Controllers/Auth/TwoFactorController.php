<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\SessionIssuer;
use App\Services\Auth\TwoFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * One's own two-factor login (spec 039, FR-036, FR-038): start, confirm with
 * a first code, regenerate recovery codes, turn it off. Refused to a support
 * session (not_impersonating).
 */
class TwoFactorController extends Controller
{
    public function __construct(private readonly TwoFactor $twoFactor) {}

    public function store(Request $request): JsonResponse
    {
        $started = $this->twoFactor->start($request->user());

        return $started
            ? apiResponse(__('Scan the code with your authenticator app, then confirm a code.'), 200, $started)
            : apiResponse(__('Two-factor login is already on.'), 409);
    }

    public function confirm(Request $request, SessionIssuer $issuer): JsonResponse
    {
        $validated = $request->validate(['code' => ['required', 'digits:6']]);

        /** @var User $user */
        $user = $request->user();
        $codes = $this->twoFactor->confirm($user, $validated['code']);

        if ($codes === null) {
            throw ValidationException::withMessages(['code' => __('settings.errors.two_factor_failed')]);
        }

        $body = ['recovery_codes' => $codes];

        // An enrol-only token (the owner requires two-factor) gives way to a full one.
        $current = $user->currentAccessToken();

        if (! $current->can('*')) {
            $body['token'] = $issuer->issue($user, $request, $current->device_name);
            $current->delete();
        }

        return apiResponse(__('Two-factor login is on. Keep these recovery codes somewhere safe.'), 200, $body);
    }

    public function regenerate(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required', 'string', 'current_password:sanctum']]);

        if (! $request->user()->hasTwoFactor()) {
            return apiResponse(__('Two-factor login is off.'), 409);
        }

        return apiResponse(__('New recovery codes. The old ones no longer work.'), 200, [
            'recovery_codes' => $this->twoFactor->regenerateCodes($request->user()),
        ]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required', 'string', 'current_password:sanctum']]);

        /** @var User $user */
        $user = $request->user();

        if ($this->twoFactor->required($user)) {
            return apiResponse(__('Your account requires two-factor login for admins.'), 409);
        }

        $this->twoFactor->disable($user);

        return apiResponse(__('Two-factor login is off.'));
    }
}
