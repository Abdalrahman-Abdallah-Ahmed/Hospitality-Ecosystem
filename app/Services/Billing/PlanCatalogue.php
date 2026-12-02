<?php

namespace App\Services\Billing;

use App\Enums\PlanStatus;
use App\Exceptions\DomainRuleException;
use App\Models\CreditRateSet;
use App\Models\Plan;
use App\Models\PlanVersion;
use App\Models\Subscription;
use App\Support\Audit\EventLogger;
use Illuminate\Support\Facades\DB;

/**
 * The catalogue (spec 034): plans and their versions, credit-rate sets, and
 * the copy of terms a subscription keeps. Every write is a super admin's and
 * is recorded as a platform event.
 */
class PlanCatalogue
{
    /** What a plan version prices; the rest of a version is bookkeeping. */
    private const VERSION_FIELDS = ['currency', 'included_credits', 'credit_rate_set_id', 'bands'];

    /**
     * What a subscription stores of a version (FR-010). Reading this copy,
     * never the catalogue, is what keeps a catalogue edit from changing an
     * existing customer's price.
     *
     * @param  array{bands?: array, included_credits?: int}|null  $custom
     * @return array<string, mixed>
     */
    public function snapshot(PlanVersion $version, ?array $custom = null): array
    {
        $version->loadMissing(['plan', 'creditRateSet']);

        return [
            'plan_code' => $version->plan->code,
            'plan_version' => $version->version,
            'currency' => $version->currency,
            'bands' => $custom['bands'] ?? $version->bands,
            'included_credits' => $custom['included_credits'] ?? $version->included_credits,
            'credit_rate_set_id' => $version->credit_rate_set_id,
            'credit_rate_set_version' => $version->creditRateSet->version,
            'credit_rates' => $version->creditRateSet->rates,
            'custom' => $custom !== null,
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
        $data = array_merge($latest?->only(self::VERSION_FIELDS) ?? [], array_filter(
            array_intersect_key($attributes, array_flip(self::VERSION_FIELDS)),
            fn ($value) => $value !== null,
        ));

        $this->assertValidVersion($data);

        $version = $plan->versions()->create([...$data, 'version' => ($latest?->version ?? 0) + 1]);
        EventLogger::recordPlatform('billing.plan_version_created', $version, context: ['plan_id' => $plan->id]);

        return $version;
    }

    /** @param  array<string, mixed>  $attributes */
    public function updateDraftVersion(PlanVersion $version, array $attributes): PlanVersion
    {
        $version->fill(array_intersect_key($attributes, array_flip(self::VERSION_FIELDS)));
        $this->assertValidVersion($version->only(self::VERSION_FIELDS));
        $version->save();

        EventLogger::recordPlatform('billing.plan_version_updated', $version);

        return $version;
    }

    public function publishVersion(PlanVersion $version): PlanVersion
    {
        return DB::transaction(function () use ($version) {
            if (! $version->isPublished()) {
                $version->update(['published_at' => now()]);
            }

            $version->plan->update(['current_version_id' => $version->id, 'status' => PlanStatus::PUBLISHED]);
            EventLogger::recordPlatform('billing.plan_version_published', $version);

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

        $count = Subscription::query()
            ->where('plan_version_id', $from->id)
            ->update(['migrate_to_plan_version_id' => $to->id, 'updated_at' => now()]);

        EventLogger::recordPlatform('billing.subscribers_migrated', $from, context: ['to_version_id' => $to->id, 'count' => $count]);

        return $count;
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

    /** @param  array<string, mixed>  $data */
    private function assertValidVersion(array $data): void
    {
        PlanVersion::assertValidBands($data['bands'] ?? []);

        $set = CreditRateSet::find($data['credit_rate_set_id'] ?? null);

        if (! $set?->isPublished()) {
            throw new DomainRuleException('A plan version must use a published credit-rate set.', 422);
        }
    }
}
