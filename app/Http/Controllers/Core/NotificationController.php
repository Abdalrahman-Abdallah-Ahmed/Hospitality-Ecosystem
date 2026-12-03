<?php

namespace App\Http\Controllers\Core;

use App\Http\Controllers\Controller;
use App\Http\Resources\Core\NotificationResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in user's in-app notifications (spec 035, FR-024a). Always read
 * through the user's own relation, so another user's notification is not
 * found. Credit notices are the first kind; later ones need no change here.
 */
class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'unread' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $user = $request->user();
        $page = ($validated['unread'] ?? false ? $user->unreadNotifications() : $user->notifications())
            ->paginate($validated['per_page'] ?? 15);

        // The standard paginated body, with the unread count beside the page meta.
        return apiResponse('Notifications fetched successfully.', 200, NotificationResource::collection($page)
            ->additional(['meta' => ['unread_count' => $user->unreadNotifications()->count()]]));
    }

    public function read(Request $request, string $notification): JsonResponse
    {
        $notification = $request->user()->notifications()->findOrFail($notification);
        $notification->markAsRead();

        return apiResponse('Notification marked as read.', 200, NotificationResource::make($notification));
    }

    public function readAll(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return apiResponse('Notifications marked as read.', 200);
    }
}
