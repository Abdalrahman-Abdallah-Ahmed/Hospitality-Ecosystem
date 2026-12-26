<?php

use App\Models\Hotel;
use App\Models\User;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Laravel\Sanctum\PersonalAccessToken;

function apiAuth()
{
    return request()->header('X-API-KEY') === config('app.api_key');
}

function apiResponse(string $message, int $code = 200, mixed $body = null)
{
    if ($body instanceof ResourceCollection) {
        $body = $body->response()->getData(true);
    } elseif ($body instanceof JsonResource) {
        $body = $body->resolve();
    }

    return response()->json([
        'message' => $message,
        'code' => $code,
        'body' => $body,
    ], $code);
}

/**
 * The refusal a policy gives, for a check made outside one. FrameworkErrors
 * adds the same reason to a policy's own.
 */
function unauthorizedResponse()
{
    return apiResponse(__('This action is unauthorized.'), 403, ['reason' => 'unauthorized']);
}

function unsetAttributes(array $attributes, array $keysToUnset): array
{
    foreach ($keysToUnset as $key) {
        unset($attributes[$key]);
    }

    return $attributes;
}

function invalidRelation(Hotel $hotel, array $relations): ?string
{
    foreach ($relations as $relation => $value) {
        if ($value === null) {
            continue;
        }

        $allowedIds = $hotel->{$relation}()->pluck('id')->toArray();

        if (! in_array($value, $allowedIds, true)) {
            return $relation;
        }
    }

    return null;
}

/**
 * The hotel the request works in, which a new record is attached to. A
 * submitted hotel_id is never used. A super admin never gets here: their own
 * token is refused on the hotel routes (spec 028).
 */
function resolveHotel(User $user): ?Hotel
{
    return $user->hotel;
}

/**
 * The id of the personal access token the request came with, or null for a
 * first-party session (Sanctum's TransientToken), spec 039.
 */
function currentTokenId(User $user): ?int
{
    $token = $user->currentAccessToken();

    return $token instanceof PersonalAccessToken ? (int) $token->getKey() : null;
}
