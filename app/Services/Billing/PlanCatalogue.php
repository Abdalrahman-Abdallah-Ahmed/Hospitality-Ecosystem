<?php

namespace App\Services\Billing;

use App\Enums\AiFeature;
use App\Enums\PlanStatus;
use App\Enums\SubscriptionState;
use App\Exceptions\DomainRuleException;
use App\Models\CreditRateSet;
use App\Models\Plan;
use App\Models\PlanVersion;
use App\Models\Subscription;
use App\Support\Audit\EventLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The catalogue (spec 034): plans and their versions, credit-rate sets, and
 * the copy of terms a subscription keeps. Every write is a super admin's and
 * is recorded as a platform event.
 */
class PlanCatalogue
{
    /** What a plan version prices; the rest of a version is bookkeeping. */
    private const VERSION_FIELDS = ['currency', 'included_credits', 'credit_rate_set_id', 'price_minor', 'ai_features', 'max_hotels', 'max_rooms_per_hotel'];

    /** Version fields where null is a value (no limit), not "copy the latest". */
    private const NULLABLE_FIELDS = ['max_hotels', 'max_rooms_per_hotel'];

    /**
     * What a subscription stores of a version (FR-010). Reading this copy,
     * never the catalogue, is what keeps a catalogue edit from changing an
     * existing customer's price.
     *
     * @param  array{price_minor?: int, included_credits?: int, max_hotels?: int|null, max_rooms_per_hotel?: int|null}|null  $custom
     * @return array<string, mixed>
     */
    public function snapshot(PlanVersion $version, ?array $custom = null): array
    {
        $version->loadMissing(['plan', 'creditRateSet']);

        // A custom key that is present wins, even as null (no limit): `??` would fall
        // back to the plan for an unlimited custom limit.
        $pick = fn (string $key, mixed $planValue) => $custom !== null && array_key_exists($key, $custom) ? $custom[$key] : $planValue;

        return [
            'plan_code' => $version->plan->code,
            'plan_name' => $version->plan->name,
            'plan_version' => $version->version,
            'currency' => $version->currency,
            'price_minor' => $pick('price_minor', $version->price_minor),
            'included_credits' => $pick('included_credits', $version->included_credits),
            'credit_rate_set_id' => $version->credit_rate_set_id,
            'credit_rate_set_version' => $version->creditRateSet->version,
            'credit_rates' => $version->creditRateSet->rates,
            'custom' => $custom !== null,
            // Spec 044: what the plan includes and allows.
            'ai_features' => $version->ai_features ?? AiFeature::values(),
            'max_hotels' => $pick('max_hotels', $version->max_hotels),
            'max_rooms_per_hotel' => $pick('max_rooms_per_hotel', $version->max_rooms_per_hotel),
        ];
    }

    /** The version an account may choose: its plan offered, the version current. */
    public function assertOffered(PlanVersion $version): void
    {
        $plan = $version->plan;

        if (! $version->isPublished() || $plan->status !== PlanStatus::PUBLISHED || $plan->current_version_id !== $version->id) {
            throw new DomainRuleException(__('billing.plan_unavailable'), 422);
        }
    }

    /** @param  array<string, mixed>  $attributes  plan fields plus the first version's */
    public function createPlan(array $attributes): Plan
    {
        return DB::transaction(function () use ($attributes) {
            $plan = Plan::create([
                'code' => $attributes['code'],
                'name' => $attributes['name'],
                'description' => $attributes['description'] ?? null,
                'status' => PlanStatus::DRAFT,
            ]);

            $this->createVersion($plan, $attributes);
            EventLogger::recordPlatform('billing.plan_created', $plan);

            return $plan;
        });
    }

    /**
     * A new draft version, copying the latest one for anything not given.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function createVersion(Plan $plan, array $attributes): PlanVersion
    {
        $latest = $plan->versions()->orderByDesc('version')->first();
        $given = array_intersect_key($attributes, array_flip(self::VERSION_FIELDS));
        $data = array_merge(
            $latest?->only(self::VERSION_FIELDS) ?? [],
            array_filter($given, fn ($value, $key) => $value !== null || in_array($key, self::NULLABLE_FIELDS, true), ARRAY_FILTER_USE_BOTH),
        );

        $this->assertValidVersion($data, $plan);

        $version = $plan->versions()->create([...$data, 'version' => ($latest?->version ?? 0) + 1]);
        EventLogger::recordPlatform('billing.plan_version_created', $version, context: ['plan_id' => $plan->id]);

        return $version;
    }

    /** @param  array<string, mixed>  $attributes */
    public function updateDraftVersion(PlanVersion $version, array $attributes): PlanVersion
    {
        $version->fill(array_intersect_key($attributes, array_flip(self::VERSION_FIELDS)));
        $this->assertValidVersion($version->only(self::VERSION_FIELDS), $version->plan);
        $version->save();

        EventLogger::recordPlatform('billing.plan_version_updated', $version);

        return $version;
    }

    public function publishVersion(PlanVersion $version): PlanVersion
    {
        $this->assertFreeWhenFallback($version->plan, $version->price_minor);

        return DB::transaction(function () use ($version) {
            if (! $version->isPublished()) {
                $version->update(['published_at' => now()]);
            }

            $version->plan->update(['current_version_id' => $version->id, 'status' => PlanStatus::PUBLISHED]);
            EventLogger::recordPlatform('billing.plan_version_published', $version);

            // Free accounts follow the Free plan's newest version from their
            // next month (spec 044, SC-005), through the usual migration.
            if ($version->plan->is_free_fallback) {
                $this->scheduleMigration(Subscription::query()
                    ->where('state', SubscriptionState::FREE)
                    ->whereIn('plan_version_id', $version->plan->versions()->whereKeyNot($version->id)->select('id')), $version);
            }

            return $version;
        });
    }

    public function retire(Plan $plan): Plan
    {
        $plan->update(['status' => PlanStatus::RETIRED]);
        EventLogger::recordPlatform('billing.plan_retired', $plan);

        return $plan;
    }

    /**
     * Move every subscriber of one version to another at their next renewal
     * (US7-2). Returns how many.
     */
    public function migrateSubscribers(PlanVersion $from, PlanVersion $to): int
    {
        if (! $to->isPublished() || $to->currency !== $from->currency) {
            throw new DomainRuleException(__('billing.plan_unavailable'), 422);
        }

        // Moving between the Free plan and a paid one changes the state and the
        // billing, not just the terms: that goes through a plan change (spec 044).
        if ((bool) $from->plan->is_free_fallback !== (bool) $to->plan->is_free_fallback) {
            throw new DomainRuleException(__('Subscribers cannot be migrated between the Free plan and a paid plan.'), 422);
        }

        $count = $this->scheduleMigration(Subscription::query()->where('plan_version_id', $from->id), $to);

        EventLogger::recordPlatform('billing.subscribers_migrated', $from, context: ['to_version_id' => $to->id, 'count' => $count]);

        return $count;
    }

    /**
     * Move these subscriptions to $to at their next renewal, leaving out any
     * account over $to's hotel or room limits (spec 044, FR-015a). Returns how many.
     *
     * @param  Builder<Subscription>  $subscriptions
     */
    private function scheduleMigration(Builder $subscriptions, PlanVersion $to): int
    {
        if ($to->max_hotels !== null || $to->max_rooms_per_hotel !== null) {
            $limits = app(PlanLimits::class);
            $fitting = $subscriptions->with('account')->get()
                ->filter(fn (Subscription $subscription) => $subscription->account && $limits->fits($subscription->account, $to))
                ->modelKeys();
            $subscriptions = Subscription::query()->whereKey($fitting);
        }

        return $subscriptions->update(['migrate_to_plan_version_id' => $to->id, 'updated_at' => now()]);
    }

    /** @param  array<string, int>  $rates */
    public function createRateSet(array $rates): CreditRateSet
    {
        CreditRateSet::assertValidRates($rates);

        $set = CreditRateSet::create([
            'version' => (CreditRateSet::max('version') ?? 0) + 1,
            'rates' => $rates,
        ]);

        EventLogger::recordPlatform('billing.credit_rates_created', $set);

        return $set;
    }

    /** @param  array<string, int>  $rates */
    public function updateRateSet(CreditRateSet $set, array $rates): CreditRateSet
    {
        CreditRateSet::assertValidRates($rates);
        $set->update(['rates' => $rates]);
        EventLogger::recordPlatform('billing.credit_rates_updated', $set);

        return $set;
    }

    public function publishRateSet(CreditRateSet $set): CreditRateSet
    {
        if (! $set->isPublished()) {
            $set->update(['published_at' => now()]);
            EventLogger::recordPlatform('billing.credit_rates_published', $set);
        }

        return $set;
    }

    /**
     * The current version of the plan accounts fall back to after a trial or
     * a cancellation (spec 044), or null when none is published and marked.
     */
    public function freeFallback(): ?PlanVersion
    {
        return Plan::query()->freeFallback()->first()?->currentVersion;
    }

    /**
     * Mark a plan as the Free fallback, or unmark it (spec 044, FR-002). Only
     * a plan whose current version charges nothing can hold the mark, and only
     * one plan holds it: marking one unmarks any other. Accounts already on a
     * plan keep it either way.
     */
    public function setFreeFallback(Plan $plan, bool $fallback): Plan
    {
        return DB::transaction(function () use ($plan, $fallback) {
            if ($fallback) {
                $version = $plan->currentVersion ?? throw new DomainRuleException(__('Publish a version before marking the plan as the Free plan.'), 422);
                $this->assertFreeWhenFallback($plan, $version->price_minor, true);

                Plan::query()->whereKeyNot($plan->id)->where('is_free_fallback', true)->get()
                    ->each(fn (Plan $other) => $other->forceFill(['is_free_fallback' => false])->save());
            }

            $plan->forceFill(['is_free_fallback' => $fallback])->save();
            EventLogger::recordPlatform('billing.plan_free_fallback_set', $plan, context: ['is_free_fallback' => $fallback]);

            return $plan;
        });
    }

    /**
     * A Free plan's versions charge nothing (spec 044): Free accounts follow
     * their plan's newest version and never get an order.
     */
    private function assertFreeWhenFallback(Plan $plan, mixed $price, bool $marking = false): void
    {
        if (($marking || $plan->is_free_fallback) && $price !== 0) {
            throw new DomainRuleException(__('The Free plan must charge nothing: its price must be 0.'), 422);
        }
    }

    /** @param  array<string, mixed>  $data */
    private function assertValidVersion(array $data, Plan $plan): void
    {
        $price = $data['price_minor'] ?? null;

        if (! is_int($price) || $price < 0) {
            throw new DomainRuleException(__('The price must be a whole amount in minor units, zero or more.'), 422);
        }

        $this->assertFreeWhenFallback($plan, $price);

        $features = $data['ai_features'] ?? [];

        if (! is_array($features) || ! array_is_list($features) || array_diff($features, AiFeature::values()) !== [] || count($features) !== count(array_unique($features))) {
            throw new DomainRuleException(__('AI features must be distinct values from: :features.', ['features' => implode(', ', AiFeature::values())]), 422);
        }

        foreach (['max_hotels', 'max_rooms_per_hotel'] as $limit) {
            if (($data[$limit] ?? null) !== null && (! is_int($data[$limit]) || $data[$limit] < 1)) {
                throw new DomainRuleException(__('The :limit limit must be empty or at least 1.', ['limit' => __("words.plan_limits.{$limit}")]), 422);
            }
        }

        $set = CreditRateSet::find($data['credit_rate_set_id'] ?? null);

        if (! $set?->isPublished()) {
            throw new DomainRuleException(__('A plan version must use a published credit-rate set.'), 422);
        }
    }
}
