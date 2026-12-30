<?php

namespace App\Support\Import\Kinds;

/** A field a column of an imported file can be matched to (spec 055). */
final readonly class ImportField
{
    public const AMOUNT = 'amount';

    public const DATE = 'date';

    /**
     * @param  bool  $required  the file cannot be read without it
     * @param  bool  $requiredForNew  only a row that adds a record needs it
     * @param  bool  $list  one of the hotel's own names, or one value for the whole file
     * @param  self::AMOUNT|self::DATE|null  $format  what the file's number or date format decides
     */
    public function __construct(
        public string $key,
        public bool $required = false,
        public bool $requiredForNew = false,
        public bool $list = false,
        public ?string $format = null,
    ) {}
}
