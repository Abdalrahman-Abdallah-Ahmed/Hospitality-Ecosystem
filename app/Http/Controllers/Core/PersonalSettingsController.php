<?php

namespace App\Http\Controllers\Core;

use App\Enums\NotificationKind;
use App\Http\Controllers\Controller;
use App\Http\Resources\Core\NotificationPreferenceResource;
use App\Models\User;
use App\Support\Audit\EventLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in user's own settings (spec 039, FR-031, FR-052): the language
 * of their notices and their quiet hours, beside their email choices. Own
 * data only: no other user's id is accepted, so no permission is needed.
 */
class PersonalSettingsController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return apiResponse('Personal settings fetched successfully.', 200, $this->body($request->user()));
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'language' => ['sometimes', 'nullable', 'string', 'in:en,ar'],
            'quiet_hours' => ['sometimes', 'nullable', 'array'],
            'quiet_hours.start' => ['required_with:quiet_hours', 'date_format:H:i'],
            'quiet_hours.end' => ['required_with:quiet_hours', 'date_format:H:i'],
        ]);

        /** @var User $user */
        $user = $request->user();

        if (array_key_exists('language', $validated)) {
            $user->forceFill(['locale' => $validated['language']]);
        }

        if (array_key_exists('quiet_hours', $validated)) {
            $user->forceFill([
                'quiet_hours_start' => $validated['quiet_hours']['start'] ?? null,
                'quiet_hours_end' => $validated['quiet_hours']['end'] ?? null,
            ]);
        }

        $changes = [];

        foreach ($user->getDirty() as $field => $to) {
            $changes[$field] = ['from' => $user->getOriginal($field), 'to' => $to];
        }

        $user->save();

        if ($changes !== []) {
            EventLogger::record($user, 'settings_updated', changes: $changes, context: ['level' => 'personal']);
        }

        return apiResponse('Personal settings updated successfully.', 200, $this->body($user->fresh()));
    }

    /** @return array<string, mixed> */
    private function body(User $user): array
    {
        return [
            'language' => ['value' => $user->preferredLocale(), 'source' => $user->locale ? 'user' : 'hotel'],
            'quiet_hours' => $user->quietHours(),
            'notification_preferences' => collect(NotificationKind::cases())
                ->filter(fn (NotificationKind $kind) => $kind->receivableBy($user))
                ->map(fn (NotificationKind $kind) => (new NotificationPreferenceResource($kind, $user))->resolve())
                ->values()
                ->all(),
        ];
    }
}
