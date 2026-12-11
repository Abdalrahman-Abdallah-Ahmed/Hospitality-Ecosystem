<?php

namespace App\Enums;

/** How the AI concierge speaks to guests (spec 039, FR-011). */
enum ConciergeTone: string
{
    case FORMAL = 'formal';
    case FRIENDLY = 'friendly';
}
