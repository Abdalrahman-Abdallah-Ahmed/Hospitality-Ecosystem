<?php

namespace App\Ai\Guardrails\Checks;

use App\Ai\Guardrails\TurnEvidence;

/**
 * One check a reply must pass before it is sent (spec 042,
 * contracts/checks.md), named by its GuardCheck case. Deterministic: no
 * model call and no query.
 */
interface OutputCheck
{
    /**
     * Whether the reply has the problem this check looks for.
     */
    public function fails(string $reply, TurnEvidence $evidence): bool;
}
