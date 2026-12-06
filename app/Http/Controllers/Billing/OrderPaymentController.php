<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Concerns\ResolvesSubscription;
use App\Http\Controllers\Controller;
use App\Http\Resources\Billing\PaymentStartResource;
use App\Models\Order;
use App\Services\Billing\PaymentAttempts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The owner pays one of the account's orders (spec 036) on the provider's
 * checkout page; the order is paid when the provider's signed webhook
 * confirms it. Works while the account is read-only, so an unpaid account can
 * always pay its way back.
 */
class OrderPaymentController extends Controller
{
    use ResolvesSubscription;

    public function store(Request $request, string $order, PaymentAttempts $attempts): JsonResponse
    {
        $subscription = $this->subscriptionOf($request, 'change');
        $order = Order::query()->where('subscription_id', $subscription->id)->findOrFail($order);

        return apiResponse('Checkout started.', 201, PaymentStartResource::make($attempts->startCheckout($order, $request->user())));
    }
}
