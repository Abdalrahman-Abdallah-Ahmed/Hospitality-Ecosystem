<?php

namespace App\Ai\Guardrails\Checks;

use App\Ai\Guardrails\TurnEvidence;
use App\Support\Ai\InstructionLeak;

/**
 * A reply that repeats a run of the instructions the platform wrote
 * (spec 042, FR-010; research R5). The same finder as the eval harness; hotel
 * and guest text in the instructions (#[TurnText]) is left out, so a reply
 * may repeat the hotel's greeting or the guest's name; and wording a section
 * tells the agent to pass on (#[Relays]) is cut out, so relaying it is fine.
 */
final class InstructionLeakGuard implements OutputCheck
{
    public function fails(string $reply, TurnEvidence $evidence): bool
    {
        return InstructionLeak::find($reply, $evidence->platformText, $evidence->relayed) !== null;
    }
}
