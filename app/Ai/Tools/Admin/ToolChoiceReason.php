<?php

namespace App\Ai\Tools\Admin;

/**
 * Why an Advisor turn was given the tools it was (spec 041,
 * data-model.md): picked by the classifier, decided without it, or every
 * tool because the classifier could not be trusted.
 */
enum ToolChoiceReason: string
{
    case CLASSIFIED = 'classified';
    case CONFIRMATION = 'confirmation';
    case IMAGE = 'image';
    case NO_GROUP = 'no_group';
    case FALLBACK_ERROR = 'fallback_error';
    case FALLBACK_TIMEOUT = 'fallback_timeout';
    case FALLBACK_INVALID = 'fallback_invalid';
    case FALLBACK_LOW_CONFIDENCE = 'fallback_low_confidence';
}
