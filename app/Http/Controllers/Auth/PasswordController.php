<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Audit\EventLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;

/**
 * Change one's own password while signed in (spec 039, FR-034), optionally
 * ending every other session. Refused to a support session (not_impersonating).
 */
class PasswordController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string', 'current_password:sanctum'],
            'password' => ['required', 'confirmed', Password::defaults()],
            'sign_out_others' => ['sometimes', 'boolean'],
        ]);

        /** @var User $user */
        $user = $request->user();
        // Recorded below, with whether the other sessions were ended.
        EventLogger::withoutRecording(fn () => $user->forceFill(['password' => $validated['password']])->save());

        $signOut = (bool) ($validated['sign_out_others'] ?? false);

        if ($signOut) {
            $user->revokeOtherSessions();
        }

        EventLogger::record($user, 'password_changed', context: ['signed_out_others' => $signOut]);

        return apiResponse(__('Password changed successfully.'), 200, ['signed_out_others' => $signOut]);
    }
}
