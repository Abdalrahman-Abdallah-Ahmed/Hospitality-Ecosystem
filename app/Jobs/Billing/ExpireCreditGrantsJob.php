<?php

namespace App\Jobs\Billing;

use App\Enums\QueueLane;
use App\Models\CreditGrant;
use App\Services\Billing\CreditLedger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Expires what is left of every grant past its expiry (spec 035, FR-016):
 * plan credits at period end, trial credits at trial end, top-ups and
 * upgrades after 12 months. Scheduled every 15 minutes.
 *
 * Account-level work, so it runs outside any hotel's tenant context. Running
 * late changes nothing: a debit never draws from a grant past its expiry, and
 * each grant expires once.
 */
class ExpireCreditGrantsJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public function __construct()
    {
        $this->onQueue(QueueLane::DEFAULT->value);
    }

    public function handle(CreditLedger $ledger): void
    {
        CreditGrant::query()
            ->whereNull('expired_at')
            ->where('remaining', '>', 0)
            ->where('expires_at', '<=', now())
            // By id: an expired grant leaves this filter, which offset pages would skip past.
            ->lazyById()
            // One grant that fails is reported and left for the next run; it
            // never holds up the grants after it.
            ->each(fn (CreditGrant $grant) => $ledger->safely(fn () => $ledger->expire($grant, $grant->expires_at)));
    }
}
