<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\SessionResource;
use App\Models\User;
use App\Support\Audit\EventLogger;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in user's own sessions (spec 039, FR-035): list them and end one
 * or all others. A support session's token is never listed or ended here.
 */
class SessionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $sessions = $this->sessions($request->user())->orderByDesc('last_used_at')->orderByDesc('id')->get();

        return apiResponse(__('Sessions fetched successfully.'), 200, SessionResource::collection($sessions)->resolve());
    }

    public function destroy(Request $request, string $session): JsonResponse
    {
        // Token ids are bigints: anything else names no session.
        abort_unless(filter_var($session, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]), 404);

        $token = $this->sessions($request->user())->whereKey($session)->first() ?? abort(404);
        $token->delete();

        EventLogger::record($request->user(), 'session_revoked', context: ['session_id' => (string) $token->getKey()]);

        return apiResponse(__('Session ended successfully.'));
    }

    public function destroyOthers(Request $request): JsonResponse
    {
        $revoked = $request->user()->revokeOtherSessions();

        EventLogger::record($request->user(), 'session_revoked', context: ['others' => $revoked]);

        return apiResponse(__('Other sessions ended successfully.'), 200, ['revoked' => $revoked]);
    }

    private function sessions(User $user): MorphMany
    {
        return $user->tokens()->whereNull('impersonator_id');
    }
}
