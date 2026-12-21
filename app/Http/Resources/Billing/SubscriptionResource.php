<?php

namespace App\Http\Resources\Billing;

use App\Contracts\Billing\PaymentGateway;
use App\Enums\AiFeature;
use App\Enums\SubscriptionState;
use App\Models\PlanVersion;
use App\Models\Subscription;
use App\Services\Billing\PlanLimits;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * An account's subscription as its owner and admins see it (spec 034).
 * No credit rates, provider cost or exchange rate, ever (FR-029a).
 *
 * @mixin Subscription
 */
class SubscriptionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();

        return [
            'id' => $this->id,
            'state' => $this->state->value,
            'trial' => $this->state === SubscriptionState::TRIAL ? [
                'ends_at' => $this->trial_ends_at?->toIso8601String(),
                'days_remaining' => $this->daysRemainingInTrial(),
                'credit_allowance' => $this->trial_credit_allowance,
                'hotel_limit' => $this->trial_hotel_limit,
                'room_limit' => $this->trial_room_limit,
            ] : null,
            'plan' => self::plan($this->planVersion),
            'terms' => $this->terms ? self::publicTerms($this->terms) : null,
            'current_period' => $this->currentPeriod ? [
                'id' => $this->currentPeriod->id,
                'starts_at' => $this->currentPeriod->starts_at->toIso8601String(),
                'ends_at' => $this->currentPeriod->ends_at->toIso8601String(),
                'included_credits' => $this->currentPeriod->included_credits,
            ] : null,
            'pending_choice' => $this->pending_plan_version_id ? [
                'plan' => self::plan($this->pendingPlanVersion),
                'order_id' => $this->pending_order_id,
                'total_minor' => $this->pendingOrder?->total_minor,
                'currency' => $this->pendingOrder?->currency,
            ] : null,
            'scheduled_change' => $this->scheduled_plan_version_id ? [
                'plan' => self::plan($this->scheduledPlanVersion),
                'applies_at' => $this->currentPeriod?->ends_at->toIso8601String(),
            ] : null,
            // Spec 044: what the plan includes and how much of its limits is used.
            'ai_features' => $this->aiFeatures(),
            'limits' => app(PlanLimits::class)->usage($this->resource),
            'cancel_at_period_end' => $this->cancel_at_period_end,
            'has_custom_terms' => $this->has_custom_terms,
            'can_change_plan' => (bool) $user?->can('change', $this->resource) && ! $this->has_custom_terms,
            'billing' => self::billing($this->resource),
            'online_payment_available' => app(PaymentGateway::class)->available(),
        ];
    }

    /**
     * Billing standing (spec 036): what is overdue and the grace and
     * suspension dates, null outside grace and billing suspension.
     *
     * @return array<string, mixed>
     */
    public static function billing(Subscription $subscription): array
    {
        ['overdue' => $overdue, 'oldest_due_at' => $oldest] = $subscription->overdueSummary();

        return [
            'overdue' => $overdue,
            'oldest_due_at' => $oldest ? Carbon::parse($oldest)->toIso8601String() : null,
            'grace_ends_at' => $subscription->grace_ends_at?->toIso8601String(),
            'billing_suspended_at' => $subscription->billing_suspended_at?->toIso8601String(),
            'billing_suspension_ends_at' => $subscription->billing_suspension_ends_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed>|null */
    public static function plan(?PlanVersion $version): ?array
    {
        if (! $version) {
            return null;
        }

        return [
            'id' => $version->plan_id,
            'code' => $version->plan->code,
            'name' => $version->plan->name,
            'version' => $version->version,
            'is_free' => $version->plan->is_free_fallback,
        ];
    }

    /**
     * The terms a hotel may see: currency, the monthly price of the whole account (spec 045),
     * included credits, the AI features and the hotel and per-hotel room limits.
     *
     * @param  array<string, mixed>  $terms
     * @return array<string, mixed>
     */
    public static function publicTerms(array $terms): array
    {
        return [
            'currency' => $terms['currency'],
            'included_credits' => $terms['included_credits'],
            'price_minor' => $terms['price_minor'],
            'ai_features' => $terms['ai_features'] ?? AiFeature::values(),
            'max_hotels' => $terms['max_hotels'] ?? null,
            'max_rooms_per_hotel' => $terms['max_rooms_per_hotel'] ?? null,
        ];
    }
}
