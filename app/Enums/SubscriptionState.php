<?php

namespace App\Enums;

/**
 * Where an account's subscription stands (spec 034).
 *
 * `grace` and `billing_suspended` are entered and left only by
 * App\Services\Billing\BillingStanding (spec 036): an overdue platform order
 * starts grace, an unpaid one at grace end suspends, and paying or voiding the
 * last overdue order lifts either.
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
     *
     * @return list<self>
     */
    public static function readOnly(): array
    {
        return [self::EXPIRED, self::BILLING_SUSPENDED];
    }

    /**
     * States whose periods keep renewing and that can buy top-ups: grace keeps
     * full service (spec 036).
     *
     * @return list<self>
     */
    public static function renewing(): array
    {
        return [self::ACTIVE, self::GRACE];
    }

    public function renews(): bool
    {
        return in_array($this, self::renewing(), true);
    }

    /**
     * States whose platform orders fall due: the account is paying, including
     * a cancelled one until its period ends (spec 036, R4).
     */
    public function isPaying(): bool
    {
        return in_array($this, [self::ACTIVE, self::GRACE, self::CANCELLED], true);
    }

    /** Why a read-only account is refused writes and AI: the `reason` clients branch on. */
    public function readOnlyReason(): string
    {
        return $this === self::BILLING_SUSPENDED ? 'billing_suspended' : 'subscription_inactive';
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
