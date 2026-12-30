<?php

namespace App\Support\Import\Reservations;

use App\Support\Import\SheetReader;
use App\Support\Localization\Words;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Parse stage: reads the first sheet of an uploaded file and puts every row
 * under the import's canonical column names.
 *
 * A direct upload has no column map: its header row (row 1) is normalized
 * (case, spacing, punctuation) and translated through the synonym table in
 * config/reservation_import.php. An import confirmed from a preview (016)
 * brings the header row and column map the admin chose, and only the mapped
 * columns are read. Either way, anything not read is reported once as
 * unrecognized rather than per row.
 */
class ImportFileReader
{
    public function __construct(private SheetReader $sheets = new SheetReader) {}

    /**
     * @param  array<int|string, ?string>|null  $columnMap  sheet position => canonical field, or null to leave it unread
     * @return array{rows: list<array{row_number: int, values: array<string, mixed>}>, unrecognized: list<string>}
     *
     * @throws ImportFailed
     */
    public function read(string $path, ?string $disk = null, int $headerRow = 1, ?array $columnMap = null): array
    {
        $sheet = $this->sheets->read(fn () => Excel::toArray(new class {}, $path, $disk))[0] ?? [];

        // Rows above the header (report titles) are not data.
        $sheet = array_slice($sheet, $headerRow - 1);
        $header = array_shift($sheet) ?? [];

        [$columns, $unrecognized] = $columnMap === null ? $this->columns($header) : $this->mappedColumns($header, $columnMap);
        $this->assertRequiredColumns($columns);

        $rows = [];
        foreach ($sheet as $index => $cells) {
            $values = [];
            foreach ($columns as $position => $column) {
                // A canonical column named twice keeps its first non-empty value.
                if ($column !== null && ! filled($values[$column] ?? null)) {
                    $values[$column] = $cells[$position] ?? null;
                }
            }

            // The file's own row number: 1-based, after the header row.
            $rows[] = ['row_number' => $index + $headerRow + 1, 'values' => $values];
        }

        return ['rows' => $this->withoutTrailingBlankRows($rows), 'unrecognized' => $unrecognized];
    }

    /**
     * The head of the first sheet for a column-mapping preview (016), read
     * once with cells formatted as shown in the spreadsheet, so a date cell
     * is a date and not a serial number.
     *
     * @return array{rows: list<list<string>>, last_row: int}
     *
     * @throws ImportFailed
     */
    public function head(string $path, ?string $disk = null): array
    {
        $head = $this->sheets->heads($path, $disk, (int) config('reservation_import.preview_head_rows', 30), 1)[0] ?? ['rows' => [], 'last_row' => 0];

        return ['rows' => $head['rows'], 'last_row' => $head['last_row']];
    }

    /**
     * "Guest Phone", "guest-phone" and "GUEST_PHONE" are one header. So are the
     * ways one Arabic word is typed: "معرّف" and "معرف", "الأول" and "الاول".
     */
    public static function normalizeHeader(mixed $header): string
    {
        return SheetReader::normalizeHeader($header);
    }

    /**
     * @param  list<mixed>  $headerRow
     * @return array{0: array<int, ?string>, 1: list<string>}
     */
    private function columns(array $headerRow): array
    {
        $synonyms = config('reservation_import.header_synonyms', []);
        $canonical = config('reservation_import.canonical_columns', []);
        $columns = [];
        $unrecognized = [];

        foreach ($headerRow as $position => $raw) {
            $header = self::normalizeHeader($raw);
            if ($header === '') {
                $columns[$position] = null;

                continue;
            }

            $column = $synonyms[$header] ?? $header;
            if (in_array($column, $canonical, true)) {
                $columns[$position] = $column;
            } else {
                $columns[$position] = null;
                $unrecognized[] = trim((string) $raw);
            }
        }

        return [$columns, array_values(array_unique($unrecognized))];
    }

    /**
     * The admin's confirmed mapping is the only source of column meaning:
     * the synonym table is not consulted, and every unmapped column with a
     * header is reported as unrecognized.
     *
     * @param  list<mixed>  $headerRow
     * @param  array<int|string, ?string>  $columnMap
     * @return array{0: array<int, ?string>, 1: list<string>}
     */
    private function mappedColumns(array $headerRow, array $columnMap): array
    {
        $columns = [];
        foreach ($columnMap as $position => $field) {
            $columns[(int) $position] = $field;
        }

        $unrecognized = [];
        foreach ($headerRow as $position => $raw) {
            if (($columns[$position] ?? null) === null && trim((string) $raw) !== '') {
                $unrecognized[] = trim((string) $raw);
            }
        }

        return [$columns, array_values(array_unique($unrecognized))];
    }

    /**
     * @param  array<int, ?string>  $columns
     *
     * @throws ImportFailed
     */
    private function assertRequiredColumns(array $columns): void
    {
        $present = array_filter($columns);
        $missing = array_map(ImportFields::name(...), array_values(array_diff(config('reservation_import.required_columns', []), $present)));

        $identifiers = config('reservation_import.guest_identifier_columns', []);
        if (array_intersect($identifiers, $present) === []) {
            $missing[] = implode(__('words.or'), array_map(ImportFields::name(...), $identifiers));
        }

        if ($missing !== []) {
            throw new ImportFailed(__('The file is missing required columns: :columns. Add them to the header row and upload it again.', ['columns' => Words::list($missing)]));
        }
    }

    /**
     * Spreadsheets often carry blank rows after the data. They are not data
     * rows, so they are not counted (FR-025); a blank row between data rows
     * stays and is reported as skipped.
     *
     * @param  list<array{row_number: int, values: array<string, mixed>}>  $rows
     * @return list<array{row_number: int, values: array<string, mixed>}>
     */
    private function withoutTrailingBlankRows(array $rows): array
    {
        while ($rows !== [] && self::isBlank(end($rows)['values'])) {
            array_pop($rows);
        }

        return $rows;
    }

    /** @param array<string, mixed> $values */
    public static function isBlank(array $values): bool
    {
        return SheetReader::isBlank($values);
    }
}
