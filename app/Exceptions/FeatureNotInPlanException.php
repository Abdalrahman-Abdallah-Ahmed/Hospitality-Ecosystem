<?php

namespace App\Exceptions;

use App\Enums\AiFeature;
use App\Models\HotelGroup;
use Illuminate\Http\JsonResponse;

/**
 * An AI feature the account's plan does not include (spec 044, FR-010): the
 * AI advisor, insights, recommendations or proactive messages on the Free
 * plan. Refused before any model call, so it spends nothing.
 */
class FeatureNotInPlanException extends AiRefusedException
{
    public function __construct(public readonly HotelGroup $account, public readonly AiFeature $feature)
    {
        parent::__construct("Account [{$account->id}]'s plan does not include {$feature->value}.");
    }

    public function reason(): string
    {
        return 'not_in_plan';
    }

    public function publicMessage(): string
    {
        return __('billing.not_in_plan');
    }

    /** The `402` a client shows as an upgrade prompt: the one place its body is built. */
    public function render(): JsonResponse
    {
        return apiResponse($this->publicMessage(), 402, ['reason' => $this->reason(), 'feature' => $this->feature->value]);
    }
}
