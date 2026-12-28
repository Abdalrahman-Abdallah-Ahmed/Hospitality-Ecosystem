<?php

namespace App\Support\Import;

/**
 * Legacy exports from Arabic-locale systems write numbers with Arabic-Indic
 * (٠–٩) or Eastern Arabic-Indic (۰–۹) digits. Every parser in the import
 * reads them as the ASCII digits they are.
 */
class Digits
{
    private const MAP = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    /**
     * A value holding numbers only, with the Arabic decimal mark, thousands mark
     * and comma as the Western ones too. Left in, they would be dropped as noise
     * and "١٢٫٥٠" read as 1250. Not for other text: a note may hold a comma.
     */
    public static function numeric(string $value): string
    {
        return strtr(self::ascii($value), ['٫' => '.', '٬' => ',', '،' => ',']);
    }

    public static function ascii(string $value): string
    {
        return strtr($value, self::MAP);
    }
}
