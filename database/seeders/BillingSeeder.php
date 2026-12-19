<?php

namespace Database\Seeders;

use App\Enums\AiFeature;
use App\Enums\MeterFeature;
use App\Enums\PlanStatus;
use App\Models\CreditRateSet;
use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Models\Plan;
use App\Models\TopupPack;
use App\Services\Billing\CreditLedger;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\Subscriptions;
use Illuminate\Database\Seeder;

/**
 * Billing data for seeded databases (spec 034).
 *
 * DatabaseSeeder runs WithoutModelEvents, so the account hook that starts a
 * trial never fires: every seeded account gets its trial here. The sample
 * catalogue is for development only; real prices are entered by a super admin.
 */
class BillingSeeder extends Seeder
{
    public function run(Subscriptions $subscriptions, PlanCatalogue $catalogue, CreditLedger $ledger): void
    {
        // startTrial() fires TrialStarted, an event rather than a model event, so
        // the credit ledger grants the trial even here (spec 035).
        HotelGroup::query()->whereDoesntHave('subscription')->each(
            fn (HotelGroup $account) => $subscriptions->startTrial($account),
        );

        // The hotel hook that grants each hotel's onboarding allowance is a model
        // event, so seeded hotels get theirs here (spec 035, D27).
        Hotel::query()->each(fn (Hotel $hotel) => $ledger->grantOnboarding($hotel));

        if (! app()->environment('local', 'testing') && ! config('seeding.demo')) {
            return;
        }

        if (Plan::query()->exists()) {
            return;
        }

        // About one credit per guest reply (see the credit-rate estimate).
        $rates = $catalogue->publishRateSet($catalogue->createRateSet([
            MeterFeature::AI_MESSAGES->value => 1,
            MeterFeature::AI_INSIGHTS_GENERATED->value => 4,
            MeterFeature::RECOMMENDATIONS_GENERATED->value => 2,
            MeterFeature::GUEST_MEMORY_EXTRACTIONS->value => 1,
            MeterFeature::KNOWLEDGE_PAGES_READ->value => 1,
            MeterFeature::EMBEDDINGS_GENERATED->value => 0,
            CreditRateSet::WHATSAPP_OUTBOUND => 0,
        ]));

        foreach ([
            ['code' => 'starter', 'name' => 'Starter', 'credits' => 750, 'fees' => [150_000, 300_000, 500_000]],
            ['code' => 'pro', 'name' => 'Pro', 'credits' => 3000, 'fees' => [250_000, 450_000, 750_000]],
        ] as $sample) {
            $plan = $catalogue->createPlan([
                'code' => $sample['code'],
                'name' => $sample['name'],
                'currency' => 'EGP',
                'included_credits' => $sample['credits'],
                'credit_rate_set_id' => $rates->id,
                'bands' => [
                    ['min_rooms' => 0, 'max_rooms' => 30, 'fee_minor' => $sample['fees'][0]],
                    ['min_rooms' => 31, 'max_rooms' => 100, 'fee_minor' => $sample['fees'][1]],
                    ['min_rooms' => 101, 'max_rooms' => null, 'fee_minor' => $sample['fees'][2]],
                ],
            ]);

            $catalogue->publishVersion($plan->versions()->first());
        }

        // Where an unpaid trial goes (spec 044): the concierge only, 100
        // credits a month, one hotel of up to 30 rooms, nothing to pay.
        $free = $catalogue->createPlan([
            'code' => 'free',
            'name' => 'Free',
            'currency' => 'EGP',
            'included_credits' => 100,
            'credit_rate_set_id' => $rates->id,
            'bands' => [['min_rooms' => 0, 'max_rooms' => null, 'fee_minor' => 0]],
            'ai_features' => [AiFeature::CONCIERGE->value],
            'max_hotels' => 1,
            'max_rooms' => 30,
        ]);
        $catalogue->publishVersion($free->versions()->first());
        $catalogue->setFreeFallback($free->refresh(), true);

        TopupPack::create([
            'name' => '1,000 credits',
            'credits' => 1000,
            'price_minor' => 50_000,
            'currency' => 'EGP',
            'validity_months' => 12,
            'status' => PlanStatus::PUBLISHED,
        ]);
    }
}
