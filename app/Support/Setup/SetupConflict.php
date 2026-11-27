<?php

namespace App\Support\Setup;

use RuntimeException;

/**
 * A setup action the hotel's current state does not allow (spec 033): an
 * apply after completion, an undo with dependent records. Answered with 409.
 */
class SetupConflict extends RuntimeException
{
    /**
     * @param  list<array{kind: string, count: int}>  $blockers
     */
    public function __construct(string $message, public readonly array $blockers = [])
    {
        parent::__construct($message);
    }
}
