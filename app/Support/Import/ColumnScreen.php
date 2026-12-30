<?php

namespace App\Support\Import;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/**
 * The columns of an uploaded sheet as a matching screen shows them, with the
 * field each probably is (016, spec 055): what the hotel chose last time comes
 * first, including a column it left unmatched; then the known headings; then a
 * heading already named like a field. A field goes to the first column that
 * claims it, so no two columns are suggested the same one.
 */
class ColumnScreen
{
    private const SAMPLES = 5;

    /**
     * @param  list<list<string>>  $head  the sheet's first rows
     * @param  array<string, ?string>  $remembered  normalized heading => field, or null for left unmatched
     * @param  array<string, string>  $synonyms  normalized heading => field
     * @param  list<string>  $fields
     * @return list<array{position: int, letter: string, header: string, samples: list<string>, suggested_field: ?string}>
     */
    public static function columns(array $head, int $headerRow, array $remembered, array $synonyms, array $fields): array
    {
        $header = $head[$headerRow - 1] ?? [];
        $below = array_slice($head, $headerRow);

        $headers = [];
        for ($position = 0; $position < self::width($head, $headerRow); $position++) {
            $headers[$position] = (string) ($header[$position] ?? '');
        }
        $suggestions = self::suggest($headers, $remembered, $synonyms, $fields);

        $columns = [];
        foreach ($headers as $position => $text) {
            $letter = Coordinate::stringFromColumnIndex($position + 1);
            $samples = array_values(array_filter(array_map(fn (array $row) => (string) ($row[$position] ?? ''), $below), fn (string $value) => $value !== ''));

            $columns[] = [
                'position' => $position,
                'letter' => $letter,
                'header' => $text !== '' ? $text : __('Column :letter', ['letter' => $letter]),
                'samples' => array_slice($samples, 0, self::SAMPLES),
                'suggested_field' => $suggestions[$position],
            ];
        }

        return $columns;
    }

    /**
     * A data column can be wider than its header (blank header cells).
     *
     * @param  list<list<string>>  $head
     */
    public static function width(array $head, int $headerRow): int
    {
        return max(0, ...array_map('count', array_slice($head, max(0, $headerRow - 1))));
    }

    /**
     * @param  array<int, string>  $headers  sheet position => header text
     * @param  array<string, ?string>  $remembered
     * @param  array<string, string>  $synonyms
     * @param  list<string>  $fields
     * @return array<int, ?string> sheet position => suggested field
     */
    public static function suggest(array $headers, array $remembered, array $synonyms, array $fields): array
    {
        $suggestions = [];
        $taken = [];
        foreach ($headers as $position => $header) {
            $key = SheetReader::normalizeHeader($header);

            $field = match (true) {
                $key === '' => null,
                array_key_exists($key, $remembered) => $remembered[$key],
                default => $synonyms[$key] ?? (in_array($key, $fields, true) ? $key : null),
            };

            if ($field !== null && (isset($taken[$field]) || ! in_array($field, $fields, true))) {
                $field = null;
            }

            if ($field !== null) {
                $taken[$field] = true;
            }
            $suggestions[$position] = $field;
        }

        return $suggestions;
    }

    /**
     * The header row used last, while the sheet has that many rows within the
     * choosable range; otherwise the first row.
     */
    public static function headerRow(?int $remembered, int $lastRow, int $limit): int
    {
        $row = $remembered ?? 1;

        return $row >= 1 && $row <= min($limit, $lastRow) ? $row : 1;
    }

    /**
     * What to remember of a confirmed match: by header text, so the next export
     * may order its columns differently, and with the columns left unmatched on
     * purpose.
     *
     * @param  list<string>  $header
     * @param  array<int, ?string>  $columnMap
     * @return array<string, ?string>
     */
    public static function remember(array $header, array $columnMap): array
    {
        $columns = [];
        foreach ($columnMap as $position => $field) {
            $key = SheetReader::normalizeHeader($header[$position] ?? '');
            if ($key !== '' && ! array_key_exists($key, $columns)) {
                $columns[$key] = $field;
            }
        }

        return $columns;
    }
}
