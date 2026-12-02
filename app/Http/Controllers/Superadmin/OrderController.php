<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Generic\GenericIndexRequest;
use App\Http\Resources\Billing\OrderResource;
use App\Models\HotelGroup;
use App\Models\Order;
use App\Services\Billing\Orders;
use App\Services\Billing\SubscriptionPayments;
use App\Support\Audit\EventLogger;
use App\Support\RequestRules\GenericQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Orders across accounts (spec 034): listing an account's, recording a payment
 * by hand until the gateway (SPEC-112) does it, and corrections.
 */
class OrderController extends Controller
{
    public function __construct(
        private readonly Orders $orders,
        private readonly SubscriptionPayments $payments,
    ) {}

    public function index(GenericIndexRequest $request, HotelGroup $account): JsonResponse
    {
        $query = Order::query()->where('hotel_group_id', $account->id)->with('lines')->latest();

        return apiResponse('Orders fetched successfully.', 200, OrderResource::collection(GenericQuery::apply($query, $request)));
    }

    public function markPaid(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'max:255']]);

        $order = $this->payments->confirmPaid($order, $data['reference']);

        return apiResponse('Order marked paid.', 200, OrderResource::make($order->load('lines')));
    }

    /** Void an order, or add a correction of a given net amount (FR-024). */
    public function adjust(Request $request, HotelGroup $account): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'voids_order_id' => ['required_without:net_minor', 'uuid'],
            'net_minor' => ['required_without:voids_order_id', 'integer', 'not_in:0'],
        ]);

        $subscription = $account->subscription()->firstOrFail();

        if (isset($data['voids_order_id'])) {
            $voided = Order::query()->where('hotel_group_id', $account->id)->findOrFail($data['voids_order_id']);
            $adjustment = $this->orders->void($voided, $data['reason'], $request->user());
        } else {
            $adjustment = $this->orders->adjust($subscription, (int) $data['net_minor'], $data['reason'], $request->user());
        }

        EventLogger::recordPlatform('billing.order_adjusted', $adjustment, context: ['reason' => $data['reason']]);

        return apiResponse('Adjustment recorded.', 201, OrderResource::make($adjustment->load('lines')));
    }
}
