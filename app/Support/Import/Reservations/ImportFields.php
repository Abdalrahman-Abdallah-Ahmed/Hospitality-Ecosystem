<?php

namespace App\Support\Import\Reservations;

use App\Support\Localization\Labels;
use App\Support\Localization\Words;
use Illuminate\Support\Facades\Lang;

/**
 * How the import's own sentences name its columns (spec 053): by their code in
 * English, as the files do, and by their label in Arabic.
 */
class ImportFields
{
    public static function name(string $field): string
    {
        return Lang::has("words.import_parts.{$field}")
            ? __("words.import_parts.{$field}")
            : Words::codeOr($field, Labels::importField($field));
    }

    /** @param array<string> $fields */
    public static function names(array $fields): string
    {
        return Words::list(array_map(self::name(...), $fields));
    }
}
