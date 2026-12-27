<?php

namespace App\Http\Controllers\AiPlatform;

use App\Enums\AiFeature;
use App\Http\Controllers\Concerns\RefusesAiOutsidePlan;
use App\Http\Controllers\Controller;
use App\Http\Requests\Generic\GenericIndexRequest;
use App\Http\Resources\AiInsightsResource;
use App\Jobs\CreateAiInsightsJob;
use App\Models\AiInsights;
use App\Support\Knowledge\KnowledgeSources;
use App\Support\RequestRules\GenericQuery;

class AiInsightsController extends Controller
{
    use RefusesAiOutsidePlan;

    public function index(GenericIndexRequest $request)
    {
        $this->authorize('viewAny', AiInsights::class);

        $query = AiInsights::query();

        $insights = GenericQuery::apply($query, $request);

        // Whether each cited source can still be opened, for the whole page
        // in one query per source type (SPEC-090).
        $availability = KnowledgeSources::availability(collect($insights->items())->flatMap(fn (AiInsights $insight) => $insight->citations ?? []));

        $resources = AiInsightsResource::collection($insights);
        $resources->collection->each(fn (AiInsightsResource $resource) => $resource->withCitationAvailability($availability));

        return apiResponse(__('AI insights fetched successfully.'), 200, $resources);
    }

    public function store(GenericIndexRequest $request)
    {
        $this->authorize('create', AiInsights::class);

        $hotel = $request->user()->hotel;

        if (! $hotel) {
            return apiResponse(__('You do not belong to any hotel.'), 403);
        }

        if ($refusal = $this->refuseOutsidePlan($hotel, AiFeature::INSIGHTS)) {
            return $refusal;
        }

        $data = [
            'insight_type' => $request->input('insight_type'),
            'user' => $request->user(),
        ];

        CreateAiInsightsJob::dispatch($data);

        return apiResponse(__('AI insights job has been initiated successfully.'), 201, []);
    }
}
