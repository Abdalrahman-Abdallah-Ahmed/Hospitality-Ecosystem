<?php

namespace App\Services\Billing;

use App\Models\CreditRateSet;
use App\Models\Subscription;

/**
 * The credit rates an account is debited at (spec 035, FR-012): the copy in
 * its subscription's terms. A trial has no terms, so it pays the latest
 * published rate set. With neither, everything costs 0 and reconciliation
 * lists the actions as unpriced.
 */
class CreditRates
{
    /** @return array{rates: array<string, int>, credit_rate_set_id: ?string} */
    public function for(string $accountId): array
    {
        $terms = Subscription::query()->where('hotel_group_id', $accountId)->first()?->terms;

        if (isset($terms['credit_rates'])) {
            return ['rates' => $terms['credit_rates'], 'credit_rate_set_id' => $terms['credit_rate_set_id'] ?? null];
        }

        $published = CreditRateSet::query()->whereNotNull('published_at')->orderByDesc('version')->first();

        return ['rates' => $published?->rates ?? [], 'credit_rate_set_id' => $published?->id];
    }
}
