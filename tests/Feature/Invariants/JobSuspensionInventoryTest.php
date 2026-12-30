<?php

use App\Contracts\HasHotel;
use App\Jobs\AiCost\FlagAiCostOverrunsJob;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Jobs\Billing\EnforceBillingStandingJob;
use App\Jobs\Billing\ExpireCreditGrantsJob;
use App\Jobs\Billing\ProcessGatewayEventJob;
use App\Jobs\Billing\RefreshPendingPaymentAttemptsJob;
use App\Jobs\EvaluateProactiveTriggersJob;
use App\Jobs\ExpireRecommendationsJob;
use App\Jobs\FollowUpBookingsJob;
use App\Jobs\MatchRecommendationOutcomesJob;
use App\Jobs\Metering\RebuildUsageCountersJob;
use App\Jobs\NotifyOverdueTasksJob;
use App\Jobs\ProcessInboundWhatsAppMessageJob;
use App\Jobs\PruneImportUploadsJob;
use App\Jobs\PruneNotificationsJob;
use App\Jobs\PruneReservationImportPreviewsJob;
use App\Jobs\PurgeDeletedKnowledgeDocumentsJob;
use App\Jobs\RetryGuestMemoryExtractionsJob;
use App\Jobs\SendDailyNotificationSummariesJob;
use App\Jobs\SendWhatsAppMessageJob;
use App\Jobs\StartHousekeepingDayJob;
use Tests\Support\EntryPointDiscovery;

/*
| Spec 024 (FR-042, risk R4): a job that misses the suspension check would let
| a suspended hotel keep working through it. Every queued job is gated, filters
| the hotels it loops over, or is listed here with the reason it is neither.
*/

function suspensionLoopingJobs(): array
{
    return [
        EvaluateProactiveTriggersJob::class,
        ExpireRecommendationsJob::class,
        FollowUpBookingsJob::class,
        MatchRecommendationOutcomesJob::class,
        NotifyOverdueTasksJob::class,
        PurgeDeletedKnowledgeDocumentsJob::class,
        RetryGuestMemoryExtractionsJob::class,
        SendDailyNotificationSummariesJob::class,
        StartHousekeepingDayJob::class,
    ];
}

function suspensionExemptJobs(): array
{
    return [
        FlagAiCostOverrunsJob::class => 'Loops over accounts for a log-only margin alert',
        RebuildUsageCountersJob::class => 'Bookkeeping must stay correct during a suspension',
        PruneImportUploadsJob::class => 'Removes expired temporary uploads only (spec 055)',
        PruneReservationImportPreviewsJob::class => 'Removes expired temporary uploads only',
        PruneNotificationsJob::class => 'Removes in-app notifications older than 90 days only (spec 037)',
        SendWhatsAppMessageJob::class => 'Carries no hotel: prepared text to a phone number',
        ProcessInboundWhatsAppMessageJob::class => 'Answers a suspended hotel with the fixed reply itself, before any AI run',
        AdvanceSubscriptionsJob::class => 'Account-level billing lifecycle; a suspension does not stop the subscription clock (spec 034)',
        ExpireCreditGrantsJob::class => 'Account-level credit ledger; credits expire on their own schedule during a suspension (spec 035)',
        EnforceBillingStandingJob::class => 'Account-level billing standing; an unpaid order has its consequence whether or not the account is also suspended by hand (spec 036)',
        ProcessGatewayEventJob::class => 'Account-level payments; a payment must be recorded even for a suspended account (spec 036)',
        RefreshPendingPaymentAttemptsJob::class => 'Account-level payments; a payment must be recorded even for a suspended account (spec 038)',
    ];
}

it('gates every queued job, or says why not', function () {
    foreach (EntryPointDiscovery::queuedJobs() as $class) {
        $source = file_get_contents((new ReflectionClass($class))->getFileName());

        if (array_key_exists($class, suspensionExemptJobs())) {
            continue;
        }

        if (in_array($class, suspensionLoopingJobs(), true)) {
            expect($source)->toContain('notSuspended');

            continue;
        }

        expect(is_subclass_of($class, HasHotel::class))->toBeTrue("{$class} does not implement HasHotel")
            ->and(str_contains($source, 'SkipsWhenHotelSuspended') || str_contains($source, 'new SkipIfHotelSuspended'))->toBeTrue("{$class} does not use SkipIfHotelSuspended");
    }
});

it('finds exactly the jobs it lists', function () {
    $gated = array_filter(EntryPointDiscovery::queuedJobs(), fn (string $class) => is_subclass_of($class, HasHotel::class));

    expect($gated)->toHaveCount(12);

    foreach ([...suspensionLoopingJobs(), ...array_keys(suspensionExemptJobs())] as $class) {
        expect(EntryPointDiscovery::queuedJobs())->toContain($class);
    }
});

it('keeps the fixed reply job out of the job gate', function () {
    expect(is_subclass_of(ProcessInboundWhatsAppMessageJob::class, HasHotel::class))->toBeFalse();
});
