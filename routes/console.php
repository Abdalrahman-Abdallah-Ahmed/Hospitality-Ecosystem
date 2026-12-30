<?php

use App\Jobs\AiCost\FlagAiCostOverrunsJob;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Jobs\Billing\EnforceBillingStandingJob;
use App\Jobs\Billing\ExpireCreditGrantsJob;
use App\Jobs\Billing\RefreshPendingPaymentAttemptsJob;
use App\Jobs\EvaluateProactiveTriggersJob;
use App\Jobs\ExpireRecommendationsJob;
use App\Jobs\FollowUpBookingsJob;
use App\Jobs\MatchRecommendationOutcomesJob;
use App\Jobs\Metering\RebuildUsageCountersJob;
use App\Jobs\NotifyOverdueTasksJob;
use App\Jobs\PruneImportUploadsJob;
use App\Jobs\PruneNotificationsJob;
use App\Jobs\PruneReservationImportPreviewsJob;
use App\Jobs\PurgeDeletedKnowledgeDocumentsJob;
use App\Jobs\RetryGuestMemoryExtractionsJob;
use App\Jobs\SendDailyNotificationSummariesJob;
use App\Jobs\StartHousekeepingDayJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Infers recommendation -> booking links where nothing observed one directly.
// Runs after the usual night-audit window so the day's activity has settled.
Schedule::job(new MatchRecommendationOutcomesJob)->dailyAt('03:30');

// Rebuilds every usage counter from the meter events behind it. Counters are
// maintained incrementally as usage happens; this is the safety net that
// catches drift, and it logs any it finds rather than quietly correcting it.
Schedule::job(new RebuildUsageCountersJob)->dailyAt('04:00');

// Removes knowledge documents deleted more than 30 days ago, for good: the
// row, its passages and its files. Until then they can be restored.
Schedule::job(new PurgeDeletedKnowledgeDocumentsJob)->dailyAt('04:15');
// Unfinished column-mapping uploads hold guest data; they go once expired (016).
Schedule::job(new PruneReservationImportPreviewsJob)->hourly();

// The same for uploads of rooms, activities and sales (spec 055).
Schedule::job(new PruneImportUploadsJob)->hourly();

// Starts each hotel's housekeeping day: stay-over rooms become dirty with one
// cleaning task each. Hourly, so every time zone gets its own local date; the
// job runs once per hotel and date however often it fires.
Schedule::job(new StartHousekeepingDayJob)->hourly();

// Flags accounts whose AI cost has passed a configured share of what they
// pay. Alert only — it never throttles: a thin margin is a commercial
// conversation, not a decision for a cron job. Runs after the counter
// rebuild so the day's activity has settled.
Schedule::job(new FlagAiCostOverrunsJob)->dailyAt('04:30');

// In-app notifications and their receipts are kept 90 days (spec 037).
Schedule::job(new PruneNotificationsJob)->dailyAt('04:45');

// Expires recommendations awaiting approval or an offer once their stay is
// over. Hourly, so each hotel's own date decides when that is.
Schedule::job(new ExpireRecommendationsJob)->hourly();

// Gives a guest memory extraction that failed or hit the spend ceiling its
// one retry, a day later (SPEC-084 FR-036).
Schedule::job(new RetryGuestMemoryExtractionsJob)->hourly()->withoutOverlapping();

// Finds the proactive Concierge messages each hotel's triggers call for and
// sends the ones due. Hotels with proactive messaging off are skipped; a
// message is created at most once per guest and event however often this runs.
Schedule::job(new EvaluateProactiveTriggersJob)->everyFifteenMinutes()->withoutOverlapping();

// Staff notices (spec 037): open tasks past their due date, to the assignees,
// then to tasks.update holders two hours later. Each notice goes out once.
Schedule::job(new NotifyOverdueTasksJob)->everyFifteenMinutes()->withoutOverlapping();

// Bookings (spec 048): one reminder to staff of a guest's booking they have
// not answered, and guest messages whose job was lost are closed. It never
// changes a booking's status: bookings do not expire.
Schedule::job(new FollowUpBookingsJob)->everyFiveMinutes()->withoutOverlapping();

// Morning summaries (spec 037): arrivals without a room and yesterday's unsent
// guest messages, at 08:00 hotel time, once per hotel and day, when non-empty.
Schedule::job(new SendDailyNotificationSummariesJob)->hourly()->withoutOverlapping();

// Subscriptions (spec 034): trial reminders, expiry and renewal, catching up on
// missed runs. Every step is idempotent, so a double run changes nothing.
Schedule::job(new AdvanceSubscriptionsJob)->everyFifteenMinutes()->withoutOverlapping();

// Billing standing (spec 036): overdue orders start grace, unpaid grace ends
// in a billing suspension, and a long suspension ends the subscription.
Schedule::job(new EnforceBillingStandingJob)->everyFifteenMinutes()->withoutOverlapping();

// Payment attempts (spec 038): pending attempts are checked with the provider
// every 5 minutes and abandoned once long expired.
// Does nothing while no provider is configured.
Schedule::job(new RefreshPendingPaymentAttemptsJob)->everyFiveMinutes()->withoutOverlapping();

// AI credits (spec 035): what is left of a grant past its expiry expires. Each
// grant expires once, so a double run changes nothing.
Schedule::job(new ExpireCreditGrantsJob)->everyFifteenMinutes()->withoutOverlapping();

// Alerts when a lane's oldest job has waited past its limit (spec 017 FR-028).
// A scheduler command, not a queued job, so a stuck lane cannot hide itself.
Schedule::command('queue:check-waits')->everyMinute()->withoutOverlapping();

// Removes tokens an hour after they expire, of every kind. An impersonation
// token stops working at its expiry; this only clears the row (spec 027).
Schedule::command('sanctum:prune-expired --hours=1')->hourly();
