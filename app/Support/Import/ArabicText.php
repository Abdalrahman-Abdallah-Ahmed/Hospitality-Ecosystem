<?php

namespace App\Support\Import;

/**
 * Arabic typed in different ways but meant as one word: with or without vowel
 * marks, stretching, or the hamza on an alef, and with either final yeh. Used
 * to compare headings and coded values, never to change text that is saved.
 */
class ArabicText
{
    public static function fold(string $text): string
    {
        $text = preg_replace('/[\x{0640}\x{064B}-\x{065F}]/u', '', $text);

        return strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي']);
    }
}
