<?php

namespace App\Http\Controllers\Superadmin;

use App\Enums\PaymentMethodKind;
use App\Http\Controllers\Controller;
use App\Http\Requests\Generic\GenericIndexRequest;
use App\Http\Requests\Superadmin\Billing\RecordPaymentRequest;
use App\Http\Resources\Billing\OrderResource;
use App\Models\HotelGroup;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Billing\Gateway\PaymentDetails;
use App\Services\Billing\Orders;
use App\Services\Billing\SubscriptionPayments;
use App\Support\Audit\EventLogger;
use App\Support\RequestRules\GenericQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Orders across accounts (spec 034): listing an account's, recording a payment
 * by hand (spec 036: with method, reference and received date), and corrections.
 */
class OrderController extends Controller
{
    public function __construct(
        private readonly Orders $orders,
        private readonly SubscriptionPayments $payments,
    ) {}

    public function index(GenericIndexRequest $request, HotelGroup $account): JsonResponse
    {
        $query = Order::query()->where('hotel_group_id', $account->id)->with('lines')->withPaymentState()->latest();

        return apiResponse(__('Orders fetched successfully.'), 200, OrderResource::collection(GenericQuery::apply($query, $request)));
    }

    public function markPaid(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'max:255']]);

        // Kept from spec 034: now a manual payment with method `other` (spec 036).
        $order = $this->payments->confirmPaid($order, $data['reference'], PaymentDetails::manual(PaymentMethodKind::OTHER, now(), $request->user()));

        return apiResponse(__('Order marked paid.'), 200, OrderResource::make($order->load(['lines', 'payment'])));
    }

    /** Record a payment received outside the gateway (spec 036, FR-026). */
    public function recordPayment(RecordPaymentRequest $request, Order $order): JsonResponse
    {
        $data = $request->validated();
        $existed = Payment::query()->where('order_id', $order->id)->exists();

        $order = $this->payments->confirmPaid($order, $data['reference'], PaymentDetails::manual(
            PaymentMethodKind::from($data['method']),
            Carbon::parse($data['received_at']),
            $request->user(),
            $data['note'] ?? null,
        ));

        return apiResponse($existed ? __('Payment already recorded.') : __('Payment recorded.'), $existed ? 200 : 201, OrderResource::make($order->load(['lines', 'payment'])));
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

        return apiResponse(__('Adjustment recorded.'), 201, OrderResource::make($adjustment->load('lines')));
    }
}
