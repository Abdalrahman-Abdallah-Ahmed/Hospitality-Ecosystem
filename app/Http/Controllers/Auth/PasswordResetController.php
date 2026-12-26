<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\ForgotPasswordRequest;
use App\Http\Requests\ResetPasswordRequest;
use App\Services\Superadmin\UserAdministration;
use Illuminate\Http\JsonResponse;

use function Illuminate\Support\defer;

/**
 * Ask for a reset link, and set a new password from an emailed link: a new
 * user's first link, or a reset link the user or a super admin asked for.
 * Public, because the person holding the link can't log in yet.
 */
class PasswordResetController extends Controller
{
    /**
     * The link is sent after the response, so an email with an account takes
     * no longer to answer than one without.
     */
    public function request(ForgotPasswordRequest $request, UserAdministration $users): JsonResponse
    {
        $email = $request->validated('email');

        defer(fn () => $users->requestReset($email));

        return apiResponse(__('If an account exists for this email, a password reset link has been sent to it.'));
    }

    public function store(ResetPasswordRequest $request, UserAdministration $users): JsonResponse
    {
        $credentials = $request->safe()->only(['token', 'email', 'password']);

        if (! $users->completeReset($credentials)) {
            return apiResponse(__('This password reset link is invalid or has expired.'), 422);
        }

        return apiResponse(__('Password set successfully.'));
    }
}
