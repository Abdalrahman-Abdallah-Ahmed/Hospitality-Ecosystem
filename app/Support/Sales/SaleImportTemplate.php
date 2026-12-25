<?php

namespace App\Support\Sales;

use App\Enums\SaleCategory;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

/**
 * The one file a hotel fills in to import its sales (spec 049): an empty
 * sheet with the headers, and a sheet that says how to fill it. Every column
 * is text, so a spreadsheet does not turn a receipt number into another one.
 */
class SaleImportTemplate implements WithMultipleSheets
{
    public const REQUIRED = ['receipt_number', 'item', 'category', 'amount', 'time'];

    /** Column => what to write in it. */
    private const COLUMNS = [
        'receipt_number' => 'The receipt or check number from your system. A number already imported is skipped.',
        'item' => 'What was sold.',
        'category' => 'One of: :categories. Spa, trips and transfers are activities; restaurant, bar and room service are food_drinks.',
        'amount' => 'The amount received, like 1200.50 or 1,200.50.',
        'time' => 'Date and time of sale in hotel time, like 2026-12-25 14:30.',
        'currency' => 'Three letters, like USD: one of your hotel\'s currencies. The hotel\'s main currency if empty.',
        'room_number' => 'The room it was charged to. The guest who was there at that time gets the sale.',
        'booking_code' => 'The code of the activity booking it pays. If staff already marked a booking as paid, leave its sale out of this file; without the code it is counted twice.',
    ];

    /** @return list<string> */
    public static function headers(): array
    {
        return array_keys(self::COLUMNS);
    }

    public function sheets(): array
    {
        $guide = [['Column', 'How to fill it']];

        foreach (self::COLUMNS as $column => $help) {
            $guide[] = [
                $column,
                (in_array($column, self::REQUIRED, true) ? 'Required. ' : 'Optional. ').str_replace(':categories', SaleCategory::list(), $help),
            ];
        }

        return [
            $this->sheet('Sales', [self::headers()], 'A:'.Coordinate::stringFromColumnIndex(count(self::COLUMNS))),
            $this->sheet('How to fill', $guide),
        ];
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function sheet(string $title, array $rows, ?string $textColumns = null): object
    {
        return new class($title, $rows, $textColumns) implements FromArray, ShouldAutoSize, WithColumnFormatting, WithTitle
        {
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
