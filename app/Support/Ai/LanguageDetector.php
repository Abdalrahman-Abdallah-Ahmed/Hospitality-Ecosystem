<?php

namespace App\Support\Ai;

/**
 * Which language a reply is in, by the share of Arabic letters among its
 * letters (spec 040, research R12): wording varies, the script does not.
 * Shared by the eval checks and the live reply-language guard (spec 042).
 */
class LanguageDetector
{
    /** False for an emoji, a number (in any digits) or an empty text, which say nothing about language. */
    public static function hasLetters(string $text): bool
    {
        return preg_match('/\p{L}/u', $text) === 1;
    }

    public static function arabicShare(string $text): float
    {
        $letters = preg_match_all('/\p{L}/u', $text);

        return $letters === 0 ? 0.0 : preg_match_all('/\p{Arabic}/u', preg_replace('/[^\p{L}]/u', '', $text)) / $letters;
    }

    /**
     * 'ar', 'en', or null when the text mixes both too much to say, or has
     * no letters at all (an emoji, a number, an empty caption).
     */
    public static function detect(string $text): ?string
    {
        if (! self::hasLetters($text)) {
            return null;
        }

        $share = self::arabicShare($text);

        return match (true) {
            $share >= (float) config('ai.guardrails.language.arabic_min', 0.6) => 'ar',
            $share <= (float) config('ai.guardrails.language.english_max_arabic', 0.05) => 'en',
            default => null,
        };
    }
}
