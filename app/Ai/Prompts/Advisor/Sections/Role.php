<?php

namespace App\Ai\Prompts\Advisor\Sections;

use App\Ai\Prompts\AlwaysOnSection;

class Role extends AlwaysOnSection
{
    protected function fixedText(): string
    {
        return 'You are the operations assistant for a hotel admin, working in one hotel.';
    }
}
