<?php

namespace App\Enums;

/** Where a grant of AI credits came from (spec 035). */
enum CreditGrantSource: string
{
    case TRIAL = 'trial';
    case PLAN_PERIOD = 'plan_period';
    case UPGRADE = 'upgrade';
    case TOPUP = 'topup';
    case ONBOARDING = 'onboarding';
    case MANUAL = 'manual';

    /** The grant that carries the current period: spent first, sets the period figures. */
    public function isPeriodGrant(): bool
    {
        return $this === self::TRIAL || $this === self::PLAN_PERIOD;
    }
}
