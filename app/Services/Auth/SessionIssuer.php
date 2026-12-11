<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * Issues a login token with what the user's session list shows (spec 039,
 * FR-035): the device name, user agent and IP it signed in from. Then checks
 * the device for a login alert (FR-040).
 */
class SessionIssuer
{
    /** The only ability of a token that may just enrol in two-factor (FR-038). */
    public const ENROL_ONLY = 'two-factor:enroll';

    public function __construct(private readonly DeviceRecognition $devices) {}

    public function issue(User $user, Request $request, ?string $deviceName, bool $enrolOnly = false): string
    {
        $userAgent = $request->userAgent() ? mb_substr($request->userAgent(), 0, 512) : null;
        $token = $user->createToken('api-token', $enrolOnly ? [self::ENROL_ONLY] : ['*']);

        $token->accessToken->forceFill([
            'ip_address' => $request->ip(),
            'last_ip' => $request->ip(),
            'user_agent' => $userAgent,
            'device_name' => $deviceName,
        ])->save();

        rescue(fn () => $this->devices->seen($user, $userAgent, $deviceName, $request->ip()), report: true);

        return $token->plainTextToken;
    }
}
