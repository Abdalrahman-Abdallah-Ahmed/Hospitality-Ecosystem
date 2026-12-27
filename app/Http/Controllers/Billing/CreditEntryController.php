<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Concerns\ResolvesSubscription;
use App\Http\Controllers\Controller;
use App\Http\Requests\Generic\GenericIndexRequest;
use App\Http\Resources\Billing\CreditEntryResource;
use App\Models\CreditEntry;
use App\Support\RequestRules\GenericQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

/**
 * The account's credit history (spec 035, FR-028): account-level lines
 * (grants, expiries, adjustments) and the lines of the hotels the caller
 * reaches. Credits only.
 */
class CreditEntryController extends Controller
{
    use ResolvesSubscription;

    public function index(GenericIndexRequest $request): JsonResponse
    {
        $subscription = $this->subscriptionOf($request, 'viewCredits');
        $reach = $this->hotelReachOf($request);

        $query = CreditEntry::query()
            ->where('hotel_group_id', $subscription->hotel_group_id)
            ->when($reach !== null, fn (Builder $q) => $q->where(fn (Builder $q) => $q->whereNull('hotel_id')->orWhereIn('hotel_id', $reach)))
            ->with(['hotel:id,name', 'grant'])
            ->orderByDesc('occurred_at');

        return apiResponse(__('Credit history fetched successfully.'), 200, CreditEntryResource::collection(GenericQuery::apply($query, $request)));
    }
}
