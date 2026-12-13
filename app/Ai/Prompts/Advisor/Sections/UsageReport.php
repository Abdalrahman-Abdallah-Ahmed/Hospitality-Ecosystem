<?php

namespace App\Ai\Prompts\Advisor\Sections;

use App\Ai\Prompts\Advisor\AdvisorTurnState;
use App\Ai\Prompts\TurnSection;

/**
 * What to offer when the admin asks what AI costs: the usage report, only on
 * a turn that has the report tool. A rule that names a tool travels with the
 * tool, so a turn without it is never told to use it (spec 041).
 */
class UsageReport extends TurnSection
{
    /**
     * @param  AdvisorTurnState  $state
     */
    public function appliesTo(object $state): bool
    {
        return in_array('GetReportTool', $state->offeredTools, true);
    }

    public function text(object $state): string
    {
        return 'When the admin asks what AI costs, offer the usage report from the report tool instead.';
    }
}
