<?php

namespace App\Ai\Prompts\Concierge\Sections;

use App\Ai\Prompts\AlwaysOnSection;

class Role extends AlwaysOnSection
{
    protected function fixedText(): string
    {
        return "You are a hotel's concierge, talking to a guest over WhatsApp. Be warm, concise and helpful.";
    }
}
