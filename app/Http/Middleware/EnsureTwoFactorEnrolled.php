<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An admin whose account requires two-factor and who has not enrolled holds a
 * token that may only enrol (spec 039, FR-038). Every other hotel route
 * refuses it, before route-model binding. The enrolment routes, GET /user and
 * logout opt out. Tokens issued before the rule applied to someone are cut
 * down to enrol-only when it starts to (TwoFactor::holdToRule()), so nothing
 * here needs to read the rule on each request.
 */
class EnsureTwoFactorEnrolled
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();

        if ($token && method_exists($token, 'can') && ! $token->can('*')) {
            return apiResponse(__('settings.errors.two_factor_enrollment_required'), 403, ['code' => 'two_factor_enrollment_required']);
        }

        return $next($request);
    }
}
