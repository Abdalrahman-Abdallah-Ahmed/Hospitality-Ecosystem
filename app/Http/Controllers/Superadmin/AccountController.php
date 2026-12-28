<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Superadmin\AccountIndexRequest;
use App\Http\Requests\Superadmin\StoreAccountRequest;
use App\Http\Requests\Superadmin\SuspendRequest;
use App\Http\Requests\Superadmin\UpdateAccountRequest;
use App\Http\Resources\Superadmin\AccountResource;
use App\Models\HotelGroup;
use App\Services\Superadmin\AccountAdministration;
use App\Services\Superadmin\Suspension;
use App\Support\RequestRules\GenericQuery;
use Illuminate\Http\JsonResponse;

/**
 * Accounts across the platform. The route guard is the authorization: this
 * calls no tenant policy.
 */
class AccountController extends Controller
{
    public function __construct(
        private readonly AccountAdministration $accounts,
        private readonly Suspension $suspension,
    ) {}

    public function index(AccountIndexRequest $request): JsonResponse
    {
        $query = HotelGroup::query()->withCount('hotels')->withUserCount()->with('subscription.planVersion.plan');

        $suspended = $request->suspendedFilter();

        if ($suspended !== null) {
            $suspended ? $query->suspended() : $query->whereNull('hotel_groups.suspended_at');
        }

        $filter = $request->input('filter', []);

        if ($state = $filter['subscription_state'] ?? null) {
            $query->whereHas('subscription', fn ($subscription) => $subscription->where('state', $state));
        }

        if ($planId = $filter['plan_id'] ?? null) {
            $query->whereHas('subscription.planVersion', fn ($version) => $version->where('plan_id', $planId));
        }

        return apiResponse(__('Accounts fetched successfully.'), 200, AccountResource::collection(GenericQuery::apply($query, $request)));
    }

    public function store(StoreAccountRequest $request): JsonResponse
    {
        $account = $this->accounts->create($request->validated());

        return apiResponse(__('Account created successfully.'), 201, $this->resource($account));
    }

    public function show(HotelGroup $account): JsonResponse
    {
        return apiResponse(__('Account fetched successfully.'), 200, $this->resource($account));
    }

    public function update(UpdateAccountRequest $request, HotelGroup $account): JsonResponse
    {
        $account = $this->accounts->update($account, $request->validated());

        return apiResponse(__('Account updated successfully.'), 200, $this->resource($account));
    }

    public function destroy(HotelGroup $account): JsonResponse
    {
        $this->accounts->delete($account);

        return apiResponse(__('Account deleted successfully.'));
    }

    public function suspend(SuspendRequest $request, HotelGroup $account): JsonResponse
    {
        $account = $this->suspension->suspendAccount($account, $request->validated('reason'), $request->user());

        return apiResponse(__('Account suspended successfully.'), 200, $this->resource($account));
    }

    public function reactivate(HotelGroup $account): JsonResponse
    {
        $account = $this->suspension->reactivateAccount($account);

        return apiResponse(__('Account reactivated successfully.'), 200, $this->resource($account));
    }

    /**
     * Read back so every response has its column defaults and counts.
     */
    private function resource(HotelGroup $account): AccountResource
    {
        return AccountResource::make(
            HotelGroup::query()->withCount('hotels')->withUserCount()->with('subscription.planVersion.plan')->findOrFail($account->getKey()),
        );
    }
}
