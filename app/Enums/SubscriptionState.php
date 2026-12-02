<?php

namespace App\Enums;

/**
 * Where an account's subscription stands (spec 034).
 *
 * `grace` and `billing_suspended` are defined here so every reader knows them,
 * but only the payments spec (SPEC-112) enters and leaves them.
 */
enum SubscriptionState: string
{
    case TRIAL = 'trial';
    case ACTIVE = 'active';
    case GRACE = 'grace';
    case BILLING_SUSPENDED = 'billing_suspended';
    case CANCELLED = 'cancelled';
    case EXPIRED = 'expired';

    /**
     * States in which the account can read but not write, and no AI runs.
     * SPEC-112 adds BILLING_SUSPENDED here.
     *
     * @return list<self>
     */
    public static function readOnly(): array
    {
        return [self::EXPIRED];
    }

    public function isReadOnly(): bool
    {
        return in_array($this, self::readOnly(), true);
    }

    /** States the owner can change plan from without a first payment. */
    public function awaitsFirstPayment(): bool
    {
        return $this === self::TRIAL || $this === self::EXPIRED;
    }
}
