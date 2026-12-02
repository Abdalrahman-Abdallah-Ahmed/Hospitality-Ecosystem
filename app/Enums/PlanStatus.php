<?php

namespace App\Enums;

/** Whether a plan or top-up pack is offered (spec 034). */
enum PlanStatus: string
{
    case DRAFT = 'draft';
    case PUBLISHED = 'published';
    case RETIRED = 'retired';
}
