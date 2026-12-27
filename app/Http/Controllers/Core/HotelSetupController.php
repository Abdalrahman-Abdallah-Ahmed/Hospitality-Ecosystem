<?php

namespace App\Http\Controllers\Core;

use App\Enums\PropertyFacility;
use App\Enums\PropertyPreset;
use App\Enums\PropertySize;
use App\Enums\PropertyType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Setup\ApplySetupRequest;
use App\Http\Requests\Setup\RoomPreviewRequest;
use App\Http\Requests\Setup\SetupAnswersRequest;
use App\Http\Resources\HotelSetupResource;
use App\Models\Hotel;
use App\Services\HotelSetupService;
use App\Support\Setup\PresetRecommender;
use App\Support\Setup\SetupConflict;
use Illuminate\Http\Request;

/**
 * The hotel setup wizard (spec 033): owner only, always for the hotel the
 * request works in, so no route takes a hotel id.
 */
class HotelSetupController extends Controller
{
    public function __construct(private readonly HotelSetupService $setups) {}

    public function show(Request $request)
    {
        $hotel = $this->hotel($request);
        $setup = $this->setups->setupOf($hotel);
        $blockers = $setup?->isCompleted() ? $this->setups->blockers($hotel, $setup) : [];

        return apiResponse(__('Hotel setup fetched successfully.'), 200, [
            ...HotelSetupResource::summary($setup),
            'undo' => ['available' => $setup?->isCompleted() && $blockers === [], 'blockers' => $blockers],
        ]);
    }

    public function catalog(Request $request)
    {
        $hotel = $this->hotel($request);

        return apiResponse(__('Setup catalog fetched successfully.'), 200, $this->setups->catalogFor($hotel));
    }

    public function recommend(SetupAnswersRequest $request, PresetRecommender $recommender)
    {
        $this->hotel($request);
        $answers = $request->validated();

        $result = $recommender->recommend(
            PropertyType::from($answers['property_type']),
            isset($answers['size']) ? PropertySize::from($answers['size']) : null,
            array_map(PropertyFacility::from(...), $answers['facilities'] ?? []),
        );

        return apiResponse(__('Preset recommended successfully.'), 200, [...$result, 'preset' => $result['preset']->value]);
    }

    public function roomPreview(RoomPreviewRequest $request)
    {
        $hotel = $this->hotel($request);
        $plan = $request->validated();

        return apiResponse(__('Room numbers previewed successfully.'), 200, $this->setups->previewRooms(
            $hotel,
            PropertyPreset::from($plan['preset']),
            $plan['exclude'] ?? [],
            $plan['rooms'] ?? [],
            $plan['numbering'] ?? [],
        ));
    }

    public function apply(ApplySetupRequest $request)
    {
        $hotel = $this->hotel($request);
        $plan = $request->validated();

        try {
            $result = $this->setups->apply(
                $hotel,
                $request->user(),
                $plan['answers'],
                PropertyPreset::from($plan['preset']),
                $plan['exclude'] ?? [],
                $plan['rooms'] ?? [],
                $plan['numbering'] ?? [],
            );
        } catch (SetupConflict $conflict) {
            return apiResponse($conflict->getMessage(), 409);
        }

        return apiResponse(__('Hotel set up successfully.'), 201, [
            ...$result,
            'setup' => HotelSetupResource::summary($result['setup']),
        ]);
    }

    public function undo(Request $request)
    {
        $hotel = $this->hotel($request);

        try {
            $result = $this->setups->undo($hotel);
        } catch (SetupConflict $conflict) {
            return apiResponse($conflict->getMessage(), 409, ['blockers' => $conflict->blockers]);
        }

        return apiResponse(__('Hotel setup undone successfully.'), 200, [
            'setup' => HotelSetupResource::summary($result['setup']),
            'removed' => $result['removed'],
        ]);
    }

    public function dismiss(Request $request)
    {
        $hotel = $this->hotel($request);

        try {
            $setup = $this->setups->dismiss($hotel);
        } catch (SetupConflict $conflict) {
            return apiResponse($conflict->getMessage(), 409);
        }

        return apiResponse(__('Setup reminder dismissed successfully.'), 200, HotelSetupResource::summary($setup));
    }

    /**
     * The hotel the request works in, once the owner check passes.
     */
    private function hotel(Request $request): Hotel
    {
        $hotel = resolveHotel($request->user());

        abort_if($hotel === null, 403, __('You must belong to a hotel.'));

        $this->authorize('setup', $hotel);

        return $hotel;
    }
}
