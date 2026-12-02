<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * An AI call refused before it reached a provider (spec 034, R3): the daily
 * spend ceiling, a read-only subscription, and later (SPEC-111) an exhausted
 * credit balance. Every place that opens an AI context handles this parent,
 * so a new reason needs no change at those places.
 */
abstract class AiRefusedException extends RuntimeException
{
    /** The reason recorded on the refused AI run. */
    abstract public function reason(): string;

    /** What a hotel user may be told. Never names cost. */
    abstract public function publicMessage(): string;
}
