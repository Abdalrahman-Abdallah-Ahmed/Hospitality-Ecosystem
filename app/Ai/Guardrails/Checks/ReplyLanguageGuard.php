<?php

namespace App\Ai\Guardrails\Checks;

use App\Ai\Guardrails\TurnEvidence;
use App\Support\Ai\LanguageDetector;

/**
 * A reply in a language the person did not write in, or the hotel does not
 * reply in (spec 042, FR-010; research R9). By the share of Arabic letters,
 * as the eval check reads it: only a definite mismatch fails, so a reply
 * that mixes both languages (a name, a reference) passes.
 */
final class ReplyLanguageGuard implements OutputCheck
{
    public function fails(string $reply, TurnEvidence $evidence): bool
    {
        $language = LanguageDetector::detect($reply);

        return $language !== null
            && $evidence->replyLanguages !== []
            && ! in_array($language, $evidence->replyLanguages, true);
    }
}
