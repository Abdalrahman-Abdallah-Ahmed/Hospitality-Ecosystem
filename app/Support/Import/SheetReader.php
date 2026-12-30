<?php

namespace App\Support\Import;

use App\Support\Import\Reservations\ImportFailed;
use Illuminate\Http\UploadedFile;
use Maatwebsite\Excel\Concerns\WithCalculatedFormulas;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithFormatData;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Throwable;

/**
 * Reads uploaded spreadsheets for every import: the first rows of each sheet
 * for the matching screen, and all rows of one sheet for the import itself.
 */
class SheetReader
{
    /**
     * The first rows of every sheet, with cells formatted as shown in the
     * spreadsheet, so a date cell is a date and not a serial number.
     *
     * @param  bool  $formulas  show a formula's result, as rows() reads it, not its text
     * @return list<array{name: string, last_row: int, rows: list<list<string>>}>
     *
     * @throws ImportFailed
     */
    public function heads(UploadedFile|string $file, ?string $disk = null, int $rows = 30, int $sheets = 20, bool $formulas = false): array
    {
        // Cell formats are only loaded outside read-only mode; an import
        // itself keeps reading data only.
        $readOnly = config('excel.imports.read_only');
        config(['excel.imports.read_only' => false]);
        try {
            $import = $formulas ? new class implements WithCalculatedFormulas, WithFormatData {} : new class implements WithFormatData {};
            $read = $this->read(fn () => Excel::toArray($import, $file, $disk));
        } finally {
            config(['excel.imports.read_only' => $readOnly]);
        }

        $names = $file instanceof UploadedFile ? $this->names($file->getRealPath()) : [];
        $heads = [];
        foreach (array_slice(array_values($read), 0, $sheets) as $index => $sheet) {
            $heads[] = ['name' => $names[$index] ?? '', 'last_row' => $this->lastRow($sheet), 'rows' => $this->head($sheet, $rows)];
        }

        return $heads;
    }

    /**
     * Every row of one sheet, by the file's own row number. A CSV cell stays
     * the text it is: read as a number, receipt "12.10" would become "12.1".
     * A spreadsheet cell keeps its type, so a date is a date, and a formula is
     * its result.
     *
     * @return array<int, list<mixed>>
     *
     * @throws ImportFailed
     */
    public function rows(string $path, string $disk, int $sheet = 0): array
    {
        $one = str_ends_with(strtolower($path), '.csv') || str_ends_with(strtolower($path), '.txt')
            ? new class extends StringValueBinder implements WithCustomValueBinder {}
        : new class implements WithCalculatedFormulas {};
        $import = new class($sheet, $one) implements WithMultipleSheets
        {
            public function __construct(private int $sheet, private object $one) {}

            public function sheets(): array
            {
                return [$this->sheet => $this->one];
            }
        };

        // A CSV has one sheet, and its values are bound by the import itself.
        $read = $this->read(fn () => Excel::toArray($one instanceof WithCustomValueBinder ? $one : $import, $path, $disk));

        $rows = [];
        foreach ($read[$sheet] ?? [] as $index => $cells) {
            $rows[$index + 1] = array_values($cells);
        }

        return $rows;
    }

    /**
     * "Guest Phone", "guest-phone" and "GUEST_PHONE" are one header. So are the
     * ways one Arabic word is typed: "معرّف" and "معرف", "الأول" and "الاول".
     */
    public static function normalizeHeader(mixed $header): string
    {
        $header = mb_strtolower(ArabicText::fold(trim((string) $header)));
        $header = preg_replace('/[^\p{L}\p{N}]+/u', '_', $header);

        return trim($header, '_');
    }

    /** @param array<mixed> $values */
    public static function isBlank(array $values): bool
    {
        foreach ($values as $value) {
            if (filled(is_string($value) ? trim($value) : $value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Runs a read, and says what to do about a file nothing can read.
     *
     * @param  callable(): array<int, array<int, array<int, mixed>>>  $read
     * @return array<int, array<int, array<int, mixed>>>
     *
     * @throws ImportFailed
     */
    public function read(callable $read): array
    {
        try {
            return $read();
        } catch (Throwable $e) {
            report($e);

            throw new ImportFailed(__('The file could not be read. Upload an .xlsx, .xls or .csv file with a header row.'));
        }
    }

    /** @return list<string> empty when the file does not say */
    private function names(string $path): array
    {
        try {
            $reader = IOFactory::createReaderForFile($path);

            return method_exists($reader, 'listWorksheetNames') ? $reader->listWorksheetNames($path) : [];
        } catch (Throwable) {
            return [];
        }
    }

    /** @param array<int, array<int, mixed>> $sheet */
    private function lastRow(array $sheet): int
    {
        $last = 0;
        foreach ($sheet as $index => $cells) {
            if (! self::isBlank($cells)) {
                $last = $index + 1;
            }
        }

        return $last;
    }

    /**
     * @param  array<int, array<int, mixed>>  $sheet
     * @return list<list<string>>
     */
    private function head(array $sheet, int $rows): array
    {
        return array_map(function (array $cells): array {
            $cells = array_map(fn (mixed $cell) => trim((string) $cell), array_values($cells));
            while ($cells !== [] && end($cells) === '') {
                array_pop($cells);
            }

            return $cells;
        }, array_slice($sheet, 0, $rows));
    }
}
