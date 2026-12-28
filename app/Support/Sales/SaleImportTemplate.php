<?php

namespace App\Support\Sales;

use App\Enums\SaleCategory;
use App\Support\Export\ReadsRightToLeft;
use App\Support\Import\Reservations\ImportFileReader;
use App\Support\Localization\Labels;
use App\Support\Localization\Locale;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

/**
 * The one file a hotel fills in to import its sales (spec 049): an empty
 * sheet with the headers, and a sheet that says how to fill it. Every column
 * is text, so a spreadsheet does not turn a receipt number into another one. It
 * is written in the request's language; an import reads either (spec 053).
 */
class SaleImportTemplate implements WithMultipleSheets
{
    public const REQUIRED = ['receipt_number', 'item', 'category', 'amount', 'time'];

    /**
     * Column => what to write in it.
     *
     * @return array<string, string>
     */
    private static function help(): array
    {
        return [
            'receipt_number' => __('The receipt or check number from your system. A number already imported is skipped.'),
            'item' => __('What was sold.'),
            'category' => __('One of: :categories. Spa, trips and transfers are activities; restaurant, bar and room service are food_drinks.', ['categories' => SaleCategory::list()]),
            'amount' => __('The amount received, like 1200.50 or 1,200.50.'),
            'time' => __('Date and time of sale in hotel time, like 2026-12-25 14:30.'),
            'currency' => __('Three letters, like USD: one of your hotel\'s currencies. The hotel\'s main currency if empty.'),
            'room_number' => __('The room it was charged to. The guest who was there at that time gets the sale.'),
            'booking_code' => __('The code of the activity booking it pays. If staff already marked a booking as paid, leave its sale out of this file; without the code it is counted twice.'),
        ];
    }

    /** A column's heading: its code in English, its name in Arabic. */
    public static function heading(string $column, ?string $locale = null): string
    {
        return __("words.sale_import_columns.{$column}", [], $locale);
    }

    /**
     * The column of every heading an import accepts, in each language, as
     * ImportFileReader::normalizeHeader() returns it.
     *
     * @return array<string, string>
     */
    public static function columnsByHeading(): array
    {
        $columns = [];

        foreach (Locale::SUPPORTED as $locale) {
            foreach (array_keys(self::help()) as $column) {
                $columns[ImportFileReader::normalizeHeader(self::heading($column, $locale))] = $column;
            }
        }

        return $columns;
    }

    /**
     * The category of every value an import accepts: its code, or its name in
     * either language.
     *
     * @return array<string, SaleCategory>
     */
    public static function categoriesByName(): array
    {
        $categories = [];

        foreach (SaleCategory::cases() as $category) {
            $categories[$category->value] = $category;

            foreach (Locale::SUPPORTED as $locale) {
                $name = Locale::as($locale, fn () => Labels::enum($category));
                $categories[ImportFileReader::normalizeHeader($name)] = $category;
            }
        }

        return $categories;
    }

    public function sheets(): array
    {
        $headings = array_map(fn (string $column) => self::heading($column), array_keys(self::help()));
        $guide = [[__('Column'), __('How to fill it')]];

        foreach (self::help() as $column => $help) {
            $guide[] = [self::heading($column), (in_array($column, self::REQUIRED, true) ? __('Required.') : __('Optional.')).' '.$help];
        }

        return [
            $this->sheet(__('Sales'), [$headings], 'A:'.Coordinate::stringFromColumnIndex(count($headings))),
            $this->sheet(__('How to fill'), $guide),
        ];
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function sheet(string $title, array $rows, ?string $textColumns = null): object
    {
        return new class($title, $rows, $textColumns) implements FromArray, ShouldAutoSize, WithColumnFormatting, WithEvents, WithTitle
        {
            use ReadsRightToLeft;

            public function __construct(private string $title, private array $rows, private ?string $textColumns) {}

            public function array(): array
            {
                return $this->rows;
            }

            public function title(): string
            {
                return $this->title;
            }

            public function columnFormats(): array
            {
                return $this->textColumns ? [$this->textColumns => NumberFormat::FORMAT_TEXT] : [];
            }
        };
    }
}
