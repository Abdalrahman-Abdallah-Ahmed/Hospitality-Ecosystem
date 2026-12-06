<?php

namespace App\Jobs\Billing;

use App\Contracts\Billing\PaymentGateway;
use App\Enums\QueueLane;
use App\Models\PaymentAttempt;
use App\Services\Billing\PaymentAttempts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Settles payment attempts whose owner never came back and whose webhook
 * never arrived (spec 038, FR-009, FR-010): pending attempts are checked with
 * the provider, and those with no result long after their page closed are
 * abandoned. Does nothing while no provider is configured.
 *
 * Account-level billing data, so it runs outside any hotel's tenant context.
 */
class RefreshPendingPaymentAttemptsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct()
    {
        $this->onQueue(QueueLane::DEFAULT->value);
    }

    public function handle(PaymentAttempts $attempts, PaymentGateway $gateway): void
    {
        if (! $gateway->available()) {
            return;
        }

        $attempts->abandonExpired();

        PaymentAttempt::query()
            ->checkable()
            ->where('provider', $gateway->name())
            ->whereNotNull('provider_session_id')
            ->chunkById(50, fn ($pending) => $pending->each(function (PaymentAttempt $attempt) use ($attempts) {
                try {
                    $attempts->refresh($attempt);
                } catch (Throwable $e) {
                    report($e);
                }
            }));
    }
}
