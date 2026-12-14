<?php

namespace App\Ai\Guardrails;

/**
 * What a guard did on a turn (spec 042, FR-016).
 */
enum GuardAction: string
{
    /** The check itself failed, and the turn went on as it would without it. */
    case ALLOWED = 'allowed';

    /** The message was marked as the user's words and the turn got a reminder. */
    case ANNOTATED = 'annotated';

    /** The reply failed a check and the one repair passed. */
    case RETRIED = 'retried';

    /** The reply could not be repaired: the safe reply was sent. */
    case REPLACED = 'replaced';
}
