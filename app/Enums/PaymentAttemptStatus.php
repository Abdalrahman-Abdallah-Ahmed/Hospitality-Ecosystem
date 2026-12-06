<?php

namespace App\Enums;

/** Where a gateway payment attempt stands (spec 036). */
enum PaymentAttemptStatus: string
{
    case PENDING = 'pending';
    case SUCCEEDED = 'succeeded';
    case FAILED = 'failed';
    case ABANDONED = 'abandoned';

    /** A final attempt never changes again, whatever events arrive later (FR-015). */
    public function isFinal(): bool
    {
        return $this !== self::PENDING;
    }
}
