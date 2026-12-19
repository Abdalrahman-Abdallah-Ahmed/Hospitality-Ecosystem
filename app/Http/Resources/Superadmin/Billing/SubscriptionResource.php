<?php

namespace App\Http\Resources\Superadmin\Billing;

use App\Contracts\Billing\PaymentGateway;
use App\Http\Resources\Billing\SubscriptionResource as HotelSubscriptionResource;
use App\Models\Subscription;
use Illuminate\Http\Request;

/**
 * An account's subscription for a super admin (spec 034): what the hotel sees,
 * plus the full terms with credit rates, custom flag and pending migration,
 * and (spec 036) which payment provider is configured. The hotel view never
 * carries the provider (FR-028).
 *
 * @mixin Subscription
 */
class SubscriptionResource extends HotelSubscriptionResource
{
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'hotel_group_id' => $this->hotel_group_id,
            'plan_version_id' => $this->plan_version_id,
            'terms' => $this->terms,
            'trial_hotel_limit' => $this->trial_hotel_limit,
            'trial_room_limit' => $this->trial_room_limit,
            'migrate_to_plan_version_id' => $this->migrate_to_plan_version_id,
            'expired_at' => $this->expired_at?->toIso8601String(),
            'can_change_plan' => true,
            'online_payment_provider' => app(PaymentGateway::class)->name(),
        ];
    }
}
