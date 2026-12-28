<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Generic\GenericIndexRequest;
use App\Http\Resources\Superadmin\GatewayEventResource;
use App\Models\GatewayEvent;
use App\Support\RequestRules\GenericQuery;
use Illuminate\Http\JsonResponse;

/**
 * Every received provider event, across accounts (spec 036, FR-027): the
 * place to find unmatched, mismatched, failed, refunded and disputed ones.
 */
class GatewayEventController extends Controller
{
    public function index(GenericIndexRequest $request): JsonResponse
    {
        $query = GatewayEvent::query()->latest('received_at');

        return apiResponse(__('Payment events fetched successfully.'), 200, GatewayEventResource::collection(GenericQuery::apply($query, $request)));
    }

    public function show(GatewayEvent $event): JsonResponse
    {
        $resource = GatewayEventResource::make($event);
        $resource->withPayload = true;

        return apiResponse(__('Payment event fetched successfully.'), 200, $resource);
    }
}
