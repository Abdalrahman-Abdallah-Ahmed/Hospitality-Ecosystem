<?php

namespace App\Http\Controllers\Core;

use App\Enums\NotificationKind;
use App\Http\Controllers\Controller;
use App\Http\Resources\Core\NotificationResource;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The signed-in user's in-app notifications (spec 035, FR-024a). Always read
 * through the user's own relation, so another user's notification is not
 * found.
 *
 * Spec 037: the list can be filtered by hotel and by kind, and hides the
 * notices of a hotel the user no longer reaches. Account notices (no hotel)
 * always show.
 */
class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'unread' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            ...$this->filterRules(),
        ]);

        $visible = $this->visible($request->user(), $validated);
        $page = (clone $visible)
            ->when($validated['unread'] ?? false, fn (Builder $query) => $query->whereNull('read_at'))
            ->paginate($validated['per_page'] ?? 15);

        // The standard paginated body, with the unread count beside the page meta.
        return apiResponse(__('Notifications fetched successfully.'), 200, NotificationResource::collection($page)
            ->additional(['meta' => ['unread_count' => $visible->whereNull('read_at')->count()]]));
    }

    public function read(Request $request, string $notification): JsonResponse
    {
        $notification = $request->user()->notifications()->findOrFail($notification);
        $notification->markAsRead();

        return apiResponse(__('Notification marked as read.'), 200, NotificationResource::make($notification));
    }

    public function readAll(Request $request): JsonResponse
    {
        $validated = $request->validate($this->filterRules());

        $this->visible($request->user(), $validated)->whereNull('read_at')->update(['read_at' => now()]);

        return apiResponse(__('Notifications marked as read.'), 200);
    }

    /** @return array<string, list<mixed>> */
    private function filterRules(): array
    {
        return [
            'hotel_id' => ['nullable', 'uuid'],
            'kind' => ['nullable', Rule::enum(NotificationKind::class)],
        ];
    }

    /**
     * The user's notifications they may still see, narrowed by the filters.
     *
     * @param  array<string, mixed>  $filters
     */
    private function visible(User $user, array $filters): Builder
    {
        /** @var MorphMany $notifications */
        $notifications = $user->notifications();
        $reachable = $user->reachableHotelIds();

        return $notifications->getQuery()
            ->when($reachable !== null, fn (Builder $query) => $query->where(fn (Builder $visible) => $visible
                ->whereNull('data->hotel_id')
                ->orWhereIn('data->hotel_id', $reachable)))
            ->when($filters['hotel_id'] ?? null, fn (Builder $query, string $hotelId) => $query->where('data->hotel_id', $hotelId))
            ->when($filters['kind'] ?? null, fn (Builder $query, string $kind) => $query->whereIn('type', NotificationKind::from($kind)->storedTypes()));
    }
}
