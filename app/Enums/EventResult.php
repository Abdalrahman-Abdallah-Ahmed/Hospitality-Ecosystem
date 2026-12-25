<?php

namespace App\Enums;

/**
 * How a recorded action ended (the AI's, and since spec 050 a sign-in).
 */
enum EventResult: string
{
    case SUCCEEDED = 'succeeded';
    case REFUSED = 'refused'; // permission, validation or a business rule; nothing changed
    case FAILED = 'failed';   // an exception; the change was rolled back
}
