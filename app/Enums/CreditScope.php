<?php

namespace App\Enums;

/**
 * What a grant may be spent on. `knowledge` is the per-hotel onboarding
 * allowance (D27): knowledge processing of that hotel only, kept out of the
 * account's balance.
 */
enum CreditScope: string
{
    case ACCOUNT = 'account';
    case KNOWLEDGE = 'knowledge';
}
