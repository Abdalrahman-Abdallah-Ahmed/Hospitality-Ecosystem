<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Concerns\ResolvesSubscription;
use App\Http\Controllers\Controller;
use App\Http\Requests\Generic\GenericIndexRequest;
use App\Http\Resources\Billing\PaymentResource;
use App\Models\Payment;
use App\Support\RequestRules\GenericQuery;
use Illuminate\Http\JsonResponse;

/** The caller's account payments, newest first (spec 036). Admins of the account. */
class PaymentController extends Controller
{
    use ResolvesSubscription;

    public function index(GenericIndexRequest $request): JsonResponse
    {
        $subscription = $this->subscriptionOf($request, 'view');

        $query = Payment::query()->where('hotel_group_id', $subscription->hotel_group_id)->with('order')->latest('received_at');

        return apiResponse(__('Payments fetched successfully.'), 200, PaymentResource::collection(GenericQuery::apply($query, $request)));
    }
}
