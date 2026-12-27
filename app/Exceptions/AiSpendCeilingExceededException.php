<?php

namespace App\Exceptions;

use App\Models\HotelGroup;

/**
 * Thrown when an account has spent past its hard daily AI ceiling.
 *
 * Distinct from every other failure on purpose: a caller that wants to answer
 * a guest differently when the account is stopped can catch this without
 * catching genuine provider errors too.
 */
class AiSpendCeilingExceededException extends AiRefusedException
{
    public function __construct(
        public readonly HotelGroup $account,
        public readonly float $spentUsd,
        public readonly float $ceilingUsd,
    ) {
        parent::__construct(sprintf(
            'Account [%s] has spent $%s on AI today, at or past its daily ceiling of $%s. Further AI calls are stopped until tomorrow.',
            $account->name,
            number_format($spentUsd, 4),
            number_format($ceilingUsd, 2),
        ));
    }

    /**
     * What a hotel user may be told. The message above names what the
     * account spent and its ceiling — our cost of goods — so it belongs in
     * the log only, never in a response, a stored error or a reply.
     */
    public function reason(): string
    {
        return 'spend_ceiling';
    }

    public function publicMessage(): string
    {
        return __('The daily AI usage limit was reached; try again tomorrow.');
    }
}
