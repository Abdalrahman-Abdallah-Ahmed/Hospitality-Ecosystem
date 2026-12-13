<?php

namespace App\Events;

use App\Ai\Tools\Admin\ToolChoice;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The tool groups one Advisor turn was given (spec 041, FR-015): recorded on
 * the turn's AI run entry, and in an evaluation run's turn record.
 */
class AdvisorToolsChosen
{
    use Dispatchable;

    public function __construct(public readonly ToolChoice $choice) {}
}
