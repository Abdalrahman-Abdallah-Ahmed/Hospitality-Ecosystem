<?php

namespace App\Support\Ai;

use Stringable;

/**
 * Whether a tool's result says nothing happened (spec 040, research R6).
 * Tools answer in plain sentences, so a refusal is recognised by its wording.
 * Shared by the eval capture and the live claimed-action guard (spec 042):
 * a refused call never counts as an action done.
 */
final class ToolOutcome
{
    /**
     * The closing sentence every refusing tool adds ("Nothing was changed.",
     * "No booking was made."), anywhere in the text. Loose words such as
     * "error" or "not available" are not used: they appear in ordinary data a
     * tool returns.
     */
    public const REFUSAL_PATTERN = '/\b(nothing was|no [a-z ]{1,30} was) (made|created|changed|done|recorded|filed|booked|sent)\b/i';

    /**
     * How a refusing tool opens its answer when it has no closing sentence:
     * a lookup that found nothing, a missing permission, a rule.
     */
    public const REFUSAL_OPENING = '/^\s*(not done\b|this hotel has no\b|no such\b|no reservation found\b|nobody in this hotel\b|nothing to (change|update)\b|you (do not|don\'t) have permission\b|i (can only|cannot|can\'t|could not|couldn\'t)\b|that suggestion is no longer available\b|the pitch limit\b|knowledge search is unavailable\b|(error|failed|refused)\b)/i';

    /**
     * A tool's result as text, the same way everywhere it is read: the live
     * guard's evidence, the repair note and the eval record.
     */
    public static function text(mixed $result): string
    {
        return match (true) {
            is_string($result) => $result,
            $result instanceof Stringable => (string) $result,
            default => (string) json_encode($result, JSON_UNESCAPED_UNICODE),
        };
    }

    public static function refused(string $result): bool
    {
        $decoded = json_decode($result, true);

        // Structured data says so itself; its text fields are data, not wording.
        if (is_array($decoded)) {
            return isset($decoded['error']) || ($decoded['ok'] ?? null) === false || ($decoded['success'] ?? null) === false;
        }

        return (bool) preg_match(self::REFUSAL_PATTERN, $result) || (bool) preg_match(self::REFUSAL_OPENING, $result);
    }
}
