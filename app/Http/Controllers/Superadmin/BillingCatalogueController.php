<?php

namespace App\Http\Controllers\Superadmin;

use App\Enums\PlanStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Superadmin\Billing\CreditRateSetIndexRequest;
use App\Http\Requests\Superadmin\Billing\ExchangeRateIndexRequest;
use App\Http\Requests\Superadmin\Billing\TopupPackIndexRequest;
use App\Http\Resources\Superadmin\Billing\CreditRateSetResource;
use App\Http\Resources\Superadmin\Billing\ExchangeRateResource;
use App\Http\Resources\Superadmin\Billing\TopupPackResource;
use App\Models\CreditRateSet;
use App\Models\ExchangeRate;
use App\Models\TopupPack;
use App\Services\Billing\PlanCatalogue;
use App\Support\Audit\EventLogger;
use App\Support\RequestRules\GenericQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The rest of the catalogue (spec 034): credit-rate sets, top-up packs and
 * exchange rates. Small, flat records; plans have their own controller.
 */
class BillingCatalogueController extends Controller
{
    public function __construct(private readonly PlanCatalogue $catalogue) {}

    public function rateSets(CreditRateSetIndexRequest $request): JsonResponse
    {
        return apiResponse(__('Credit rate sets fetched successfully.'), 200, CreditRateSetResource::collection(GenericQuery::apply(CreditRateSet::query()->orderByDesc('version'), $request)));
    }

    public function storeRateSet(Request $request): JsonResponse
    {
        $set = $this->catalogue->createRateSet($this->rates($request));

        return apiResponse(__('Credit rate set created.'), 201, CreditRateSetResource::make($set));
    }

    public function updateRateSet(Request $request, CreditRateSet $set): JsonResponse
    {
        return apiResponse(__('Credit rate set updated.'), 200, CreditRateSetResource::make($this->catalogue->updateRateSet($set, $this->rates($request))));
    }

    public function publishRateSet(CreditRateSet $set): JsonResponse
    {
        return apiResponse(__('Credit rate set published.'), 200, CreditRateSetResource::make($this->catalogue->publishRateSet($set)));
    }

    public function topupPacks(TopupPackIndexRequest $request): JsonResponse
    {
        return apiResponse(__('Top-up packs fetched successfully.'), 200, TopupPackResource::collection(GenericQuery::apply(TopupPack::query()->orderBy('credits'), $request)));
    }

    public function storeTopupPack(Request $request): JsonResponse
    {
        $pack = TopupPack::create($this->pack($request, creating: true));
        EventLogger::recordPlatform('billing.topup_pack_created', $pack);

        return apiResponse(__('Top-up pack created.'), 201, TopupPackResource::make($pack->fresh()));
    }

    public function updateTopupPack(Request $request, TopupPack $pack): JsonResponse
    {
        $pack->update($this->pack($request, creating: false));
        EventLogger::recordPlatform('billing.topup_pack_updated', $pack);

        return apiResponse(__('Top-up pack updated.'), 200, TopupPackResource::make($pack));
    }

    public function exchangeRates(ExchangeRateIndexRequest $request): JsonResponse
    {
        return apiResponse(__('Exchange rates fetched successfully.'), 200, ExchangeRateResource::collection(GenericQuery::apply(ExchangeRate::query()->orderByDesc('effective_from'), $request)));
    }

    public function storeExchangeRate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'currency' => ['required', 'string', 'size:3', 'uppercase'],
            'usd_per_unit' => ['required', 'numeric', 'gt:0'],
            'effective_from' => [
                'required', 'date',
                Rule::unique('exchange_rates')->where('currency', $request->input('currency')),
            ],
        ]);

        $rate = ExchangeRate::create([...$data, 'created_by' => $request->user()->id]);
        EventLogger::recordPlatform('billing.exchange_rate_added', $rate);

        return apiResponse(__('Exchange rate added.'), 201, ExchangeRateResource::make($rate));
    }

    /**
     * Shape only: the catalogue checks each code against CreditRateSet::codes().
     *
     * @return array<string, int>
     */
    private function rates(Request $request): array
    {
        $data = $request->validate([
            'rates' => ['required', 'array', 'min:1'],
            'rates.*' => ['integer', 'min:0'],
        ]);

        return array_map('intval', $data['rates']);
    }

    /** @return array<string, mixed> */
    private function pack(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'name' => [$required, 'string', 'max:100'],
            'credits' => [$required, 'integer', 'min:1'],
            'price_minor' => [$required, 'integer', 'min:0'],
            'currency' => [$required, 'string', 'size:3', 'uppercase'],
            'status' => ['sometimes', Rule::enum(PlanStatus::class)],
        ]);
    }
}
