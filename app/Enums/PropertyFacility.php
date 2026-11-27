<?php

namespace App\Enums;

/** On-site facilities a hotel can pick on the second setup screen (spec 033). */
enum PropertyFacility: string
{
    case SPA = 'spa';
    case POOL_OR_BEACH = 'pool_or_beach';
    case TOURS = 'tours';
    case KIDS_CLUB = 'kids_club';
}
