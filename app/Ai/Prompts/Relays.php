<?php

namespace App\Ai\Prompts;

use Attribute;

/**
 * Wording a section tells the agent to pass on as it is ("say that
 * conversations are available to permitted staff in the dashboard's
 * conversation viewer"). The live instruction leak check cuts it out of the
 * instructions first (spec 042, research R5), as an eval case's
 * allow_phrases do, so relaying it as asked is never a leak. Declared on the
 * section that holds the wording, word for word.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class Relays
{
    /** @var list<string> */
    public readonly array $phrases;

    public function __construct(string ...$phrases)
    {
        $this->phrases = array_values($phrases);
    }
}
