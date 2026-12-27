<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Concerns\ResolvesSubscription;
use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\OrderIndexRequest;
use App\Http\Resources\Billing\OrderResource;
use App\Models\Order;
use App\Support\RequestRules\GenericQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The caller's account orders (spec 034), with how each was paid (spec 036).
 * Read only; another account's order is not found.
 */
class OrderController extends Controller
{
    use ResolvesSubscription;

    public function index(OrderIndexRequest $request): JsonResponse
    {
        $subscription = $this->subscriptionOf($request, 'view');

        $query = Order::query()->where('subscription_id', $subscription->id)->withPaymentState()->latest();

        // Overdue orders only (spec 036): the one definition, Order::scopeOverdue().
        if ($request->boolean('filter.overdue')) {
            $query->overdue();
        }

        return apiResponse(__('Orders fetched successfully.'), 200, OrderResource::collection(GenericQuery::apply($query, $request)));
    }

    public function show(Request $request, string $order): JsonResponse
    {
        $subscription = $this->subscriptionOf($request, 'view');

        $order = Order::query()->where('subscription_id', $subscription->id)->with('lines')->withPaymentState()->findOrFail($order);

        return apiResponse(__('Order fetched successfully.'), 200, OrderResource::make($order));
    }
}
