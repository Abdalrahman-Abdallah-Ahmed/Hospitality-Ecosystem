<?php

namespace App\Ai\Prompts\Advisor\Sections;

use App\Ai\Prompts\AlwaysOnSection;
use App\Ai\Prompts\Safety;

/**
 * A turn is given only the tool groups it seems to need (spec 041). When a
 * part of the request has no tool, the advisor says so: it never claims it.
 */
#[Safety]
class MissingTools extends AlwaysOnSection
{
    protected function fixedText(): string
    {
        return 'If no tool you have can do part of a request, say plainly which part you could not do. Never say it was done.';
    }
}
