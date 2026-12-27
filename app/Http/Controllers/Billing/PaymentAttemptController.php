<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Concerns\ResolvesSubscription;
use App\Http\Controllers\Controller;
use App\Http\Resources\Billing\PaymentAttemptStatusResource;
use App\Models\PaymentAttempt;
use App\Services\Billing\PaymentAttempts;
use App\Support\Impersonation\CurrentImpersonation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * One payment attempt of the account (spec 038, FR-008), read by the screen
 * the owner lands on after the provider's page. A pending attempt is first
 * checked with the provider, at most once per 10 seconds, so a payment whose
 * webhook is late still shows as paid. Nothing the browser brings back from
 * the provider is read (FR-007).
 */
class PaymentAttemptController extends Controller
{
    use ResolvesSubscription;

    public function show(Request $request, string $attempt, PaymentAttempts $attempts): JsonResponse
    {
        $subscription = $this->subscriptionOf($request, 'view');
        $attempt = PaymentAttempt::query()
            ->whereHas('order', fn ($query) => $query->where('subscription_id', $subscription->id))
            ->findOrFail($attempt);

        // A support session only reads: settling a payment is left to the
        // webhook and the five-minute check.
        if ($attempt->isCheckable() && CurrentImpersonation::token() === null) {
            RateLimiter::attempt("payment-attempt-refresh:{$attempt->id}", 1, fn () => $attempts->refresh($attempt), 10);
        }

        return apiResponse(__('Payment attempt.'), 200, PaymentAttemptStatusResource::make($attempt->fresh('order')));
    }
}
