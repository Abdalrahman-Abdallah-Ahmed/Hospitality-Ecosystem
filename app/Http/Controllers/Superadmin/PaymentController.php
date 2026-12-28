<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Generic\GenericIndexRequest;
use App\Http\Resources\Superadmin\GatewayEventResource;
use App\Http\Resources\Superadmin\PaymentAttemptResource;
use App\Http\Resources\Superadmin\PaymentResource;
use App\Models\GatewayEvent;
use App\Models\HotelGroup;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Support\RequestRules\GenericQuery;
use Illuminate\Http\JsonResponse;

/**
 * One account's payments, payment attempts and provider events (spec 036,
 * FR-027). The route file's super_admin guard is the authorization.
 */
class PaymentController extends Controller
{
    public function payments(GenericIndexRequest $request, HotelGroup $account): JsonResponse
    {
        $query = Payment::query()->where('hotel_group_id', $account->id)->with('order')->latest('received_at');

        return apiResponse(__('Payments fetched successfully.'), 200, PaymentResource::collection(GenericQuery::apply($query, $request)));
    }

    public function attempts(GenericIndexRequest $request, HotelGroup $account): JsonResponse
    {
        $query = PaymentAttempt::query()->where('hotel_group_id', $account->id)->latest();

        return apiResponse(__('Payment attempts fetched successfully.'), 200, PaymentAttemptResource::collection(GenericQuery::apply($query, $request)));
    }

    public function events(GenericIndexRequest $request, HotelGroup $account): JsonResponse
    {
        $query = GatewayEvent::query()->where('hotel_group_id', $account->id)->latest('received_at');

        return apiResponse(__('Payment events fetched successfully.'), 200, GatewayEventResource::collection(GenericQuery::apply($query, $request)));
    }
}
