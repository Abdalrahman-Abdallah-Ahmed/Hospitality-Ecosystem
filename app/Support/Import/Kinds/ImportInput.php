<?php

namespace App\Support\Import\Kinds;

use App\Enums\ImportDateOrder;
use App\Enums\ImportDecimalMark;
use App\Models\Hotel;

/** One sheet's rows under the import's fields, and how to read them (spec 055). */
final readonly class ImportInput
{
    /**
     * @param  array<int, array<string, mixed>>  $rows  the file's row number => values by field
     * @param  array<string, string>  $defaults  list field => its value for the whole file
     * @param  array<string, array<string, ?string>>  $names  field => name => the value chosen, or null for none
     * @param  array<string, array<string, string>>  $remembered  the same, from earlier files
     */
    public function __construct(
        public Hotel $hotel,
        public array $rows,
        public array $defaults = [],
        public array $names = [],
        public array $remembered = [],
        public ImportDateOrder $dateOrder = ImportDateOrder::DAY_FIRST,
        public ImportDecimalMark $decimalMark = ImportDecimalMark::DOT,
    ) {}
}
