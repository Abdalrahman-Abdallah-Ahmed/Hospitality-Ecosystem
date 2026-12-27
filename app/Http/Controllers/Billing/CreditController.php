<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Concerns\ResolvesSubscription;
use App\Http\Controllers\Controller;
use App\Http\Resources\Billing\CreditBalanceResource;
use App\Http\Resources\Billing\CreditUsageResource;
use App\Services\Billing\CreditStatement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The account's AI credits, for its admins (spec 035, FR-028): the balance
 * and credits used. Per-hotel figures are limited to the hotels the caller
 * reaches; the owner reaches all of them. Credits only, never cost.
 */
class CreditController extends Controller
{
    use ResolvesSubscription;

    public function __construct(private readonly CreditStatement $statement) {}

    public function show(Request $request): JsonResponse
    {
        $subscription = $this->subscriptionOf($request, 'viewCredits');

        return apiResponse(__('Credits fetched successfully.'), 200, CreditBalanceResource::make($this->statement->balance($subscription->hotel_group_id, $this->hotelReachOf($request))));
    }

    public function usage(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $accountId = $this->subscriptionOf($request, 'viewCredits')->hotel_group_id;
        $from = isset($validated['from']) ? Carbon::parse($validated['from']) : $this->statement->periodStart($accountId);
        $to = isset($validated['to']) ? Carbon::parse($validated['to'])->endOfDay() : now();

        return apiResponse(__('Credit usage fetched successfully.'), 200, CreditUsageResource::make($this->statement->usage($accountId, $from, $to, $this->hotelReachOf($request))));
    }
}
