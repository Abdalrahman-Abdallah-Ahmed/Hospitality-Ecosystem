<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Concerns\ResolvesSubscription;
use App\Http\Controllers\Controller;
use App\Http\Resources\Billing\PaymentStartResource;
use App\Models\Order;
use App\Services\Billing\PaymentAttempts;
use App\Support\Localization\Locale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The owner pays one of the account's orders (spec 036) on the provider's
 * checkout page; the order is paid when the provider's signed webhook
 * confirms it. Works while the account is read-only, so an unpaid account can
 * always pay its way back. An open page is given back rather than replaced
 * (spec 038).
 */
class OrderPaymentController extends Controller
{
    use ResolvesSubscription;

    public function store(Request $request, string $order, PaymentAttempts $attempts): JsonResponse
    {
        $subscription = $this->subscriptionOf($request, 'change');
        $order = Order::query()->where('subscription_id', $subscription->id)->findOrFail($order);
        $lang = $request->validate(['lang' => ['nullable', 'string', 'in:ar,en']])['lang'] ?? null;

        // The provider page's language (spec 038): asked for, else the browser's,
        // else English. Our own messages follow the request's (spec 053).
        $started = $attempts->startCheckout($order, $request->user(), $lang ?? $request->getPreferredLanguage(Locale::SUPPORTED) ?? Locale::DEFAULT);

        [$message, $code] = $started['reused'] ? [__('Checkout in progress.'), 200] : [__('Checkout started.'), 201];

        return apiResponse($message, $code, PaymentStartResource::make($started));
    }
}
