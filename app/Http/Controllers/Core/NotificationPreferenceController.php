<?php

namespace App\Http\Controllers\Core;

use App\Enums\NotificationKind;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateNotificationPreferencesRequest;
use App\Http\Resources\Core\NotificationPreferenceResource;
use App\Models\NotificationPreference;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in user's own notice settings (spec 037, FR-013 – FR-016,
 * FR-030). Every read and write is scoped to the caller: no route takes
 * another user's id, so no permission is needed.
 */
class NotificationPreferenceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return apiResponse(__('Notification preferences fetched successfully.'), 200, $this->list($request->user()));
    }

    public function update(UpdateNotificationPreferencesRequest $request): JsonResponse
    {
        $user = $request->user();

        foreach ($request->validated('preferences') as $preference) {
            NotificationPreference::updateOrCreate(
                ['user_id' => $user->id, 'kind' => $preference['kind']],
                ['email' => (bool) $preference['email']],
            );
        }

        return apiResponse(__('Notification preferences updated successfully.'), 200, $this->list($user->fresh()));
    }

    /** @return list<array<string, mixed>> */
    private function list(User $user): array
    {
        return collect(NotificationKind::cases())
            ->filter(fn (NotificationKind $kind) => $kind->receivableBy($user))
            ->map(fn (NotificationKind $kind) => (new NotificationPreferenceResource($kind, $user))->resolve())
            ->values()
            ->all();
    }
}
