<?php

namespace App\Ai\Guardrails;

/**
 * Marks a message as the user's own words (spec 042, research R4): the text
 * between a fixed pair of tags, so text shaped like instructions reaches the
 * model as something the user wrote, never as a rule. A closing tag inside
 * the text is defused, so the user cannot end the frame early.
 */
final class MessageFrame
{
    public static function wrap(string $text, string $tag): string
    {
        $text = preg_replace('/<(\s*\/\s*'.preg_quote($tag, '/').')/i', '‹$1', $text);

        return "<{$tag}>\n{$text}\n</{$tag}>";
    }
}
