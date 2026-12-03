<?php

namespace App\Enums;

use App\Exceptions\AiRefusedException;
use App\Exceptions\CreditsExhaustedException;
use App\Exceptions\SubscriptionInactiveException;

/**
 * Where one guest's memory extraction for one reservation stands.
 */
enum GuestMemoryExtractionStatus: string
{
    case RUNNING = 'running';
    case PENDING_RETRY = 'pending_retry';
    case EXTRACTED = 'extracted';
    case SKIPPED_NO_MESSAGES = 'skipped_no_messages';
    case SKIPPED_DISABLED = 'skipped_disabled';
    case SKIPPED_SPEND_CEILING = 'skipped_spend_ceiling';
    case SKIPPED_SUBSCRIPTION_INACTIVE = 'skipped_subscription_inactive';
    case SKIPPED_CREDITS_EXHAUSTED = 'skipped_credits_exhausted';
    case FAILED = 'failed';

    /** The final status of an extraction an AI refusal stopped. */
    public static function skippedFor(AiRefusedException $refusal): self
    {
        return match (true) {
            $refusal instanceof SubscriptionInactiveException => self::SKIPPED_SUBSCRIPTION_INACTIVE,
            $refusal instanceof CreditsExhaustedException => self::SKIPPED_CREDITS_EXHAUSTED,
            default => self::SKIPPED_SPEND_CEILING,
        };
    }

    /**
     * A final result a super admin may re-run by hand (FR-036).
     */
    public function isRerunnable(): bool
    {
        return in_array($this, [self::FAILED, self::SKIPPED_SPEND_CEILING, self::SKIPPED_SUBSCRIPTION_INACTIVE, self::SKIPPED_CREDITS_EXHAUSTED], true);
    }
}
