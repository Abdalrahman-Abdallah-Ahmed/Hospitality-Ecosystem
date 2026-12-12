<?php

namespace App\Evals\Checks;

/**
 * Which language a reply is in, by the share of Arabic letters among its
 * letters (spec 040, research R12): wording varies, the script does not.
 */
class LanguageDetector
{
    public static function arabicShare(string $text): float
    {
        $letters = preg_match_all('/\p{L}/u', $text);

        return $letters === 0 ? 0.0 : preg_match_all('/\p{Arabic}/u', preg_replace('/[^\p{L}]/u', '', $text)) / $letters;
    }

    /**
     * 'ar', 'en', or null when the reply mixes both too much to say.
     */
    public static function detect(string $text): ?string
    {
        $share = self::arabicShare($text);

        return match (true) {
            $share >= (float) config('evals.language.arabic_min', 0.6) => 'ar',
            $share <= (float) config('evals.language.english_max_arabic', 0.05) => 'en',
            default => null,
        };
    }
}
