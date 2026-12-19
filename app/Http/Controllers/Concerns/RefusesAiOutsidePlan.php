<?php

namespace App\Http\Controllers\Concerns;

use App\Enums\AiFeature;
use App\Exceptions\FeatureNotInPlanException;
use App\Models\Hotel;
use Illuminate\Http\JsonResponse;

/**
 * Answer `402 not_in_plan` up front for an AI feature the hotel's plan does
 * not include (spec 044, FR-010), instead of queueing a job the AI entry point
 * would refuse anyway. The entry point stays the real check.
 */
trait RefusesAiOutsidePlan
{
    protected function refuseOutsidePlan(Hotel $hotel, AiFeature $feature): ?JsonResponse
    {
        $account = $hotel->hotelGroup;

        if (! $account?->subscription || $account->subscription->includesAiFeature($feature)) {
            return null;
        }

        return (new FeatureNotInPlanException($account, $feature))->render();
    }
}
