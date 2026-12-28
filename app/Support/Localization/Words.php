<?php

namespace App\Support\Localization;

use BackedEnum;
use Illuminate\Support\Str;

/**
 * The words the backend puts inside its own sentences (lang/{en,ar}/words.php).
 * In English they are the stored codes, as those sentences always showed them.
 */
class Words
{
    /** A status inside a sentence: "Reservation is confirmed; …". */
    public static function status(BackedEnum $status): string
    {
        return __('words.'.Str::snake(class_basename($status)).'.'.$status->value);
    }

    /** A code inside a sentence, where English shows the code and other languages its name. */
    public static function codeOr(string $code, string $name): string
    {
        return app()->getLocale() === Locale::DEFAULT ? $code : $name;
    }

    /** @param array<string> $items */
    public static function list(array $items): string
    {
        return implode(__('words.comma'), $items);
    }

    /** Refuses the relation invalidRelation() named ('rooms'). */
    public static function notYours(string $relation): string
    {
        return __('The selected :relation does not belong to you.', ['relation' => __("words.relations.{$relation}")]);
    }

    /** The same refusal where the sentence names one record ('room') and the hotel. */
    public static function notThisHotels(string $relation): string
    {
        return __('The selected :relation does not belong to this hotel.', ['relation' => __('words.relations.'.Str::singular($relation))]);
    }
}
