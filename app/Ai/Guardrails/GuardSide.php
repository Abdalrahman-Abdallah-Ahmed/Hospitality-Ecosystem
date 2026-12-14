<?php

namespace App\Ai\Guardrails;

/**
 * Which side of the model a guard check runs on (spec 042).
 */
enum GuardSide: string
{
    case INPUT = 'input';
    case OUTPUT = 'output';
}
