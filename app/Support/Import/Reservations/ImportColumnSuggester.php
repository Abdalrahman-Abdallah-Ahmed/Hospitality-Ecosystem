<?php

namespace App\Support\Import\Reservations;

use App\Models\ReservationImportMapping;
use App\Support\Import\ColumnScreen;

/**
 * Which field each column of a previewed file probably is (016, FR-006 to
 * FR-008). The hotel's last confirmed mapping comes first, including a
 * column it chose to leave unmapped; then the header synonym table; then a
 * header already named like a field. A field goes to the first column that
 * claims it, so no two columns are suggested the same one.
 */
class ImportColumnSuggester
{
    /**
     * @param  array<int, string>  $headers  sheet position => header text
     * @return array<int, ?string> sheet position => suggested field
     */
    public function suggest(array $headers, ?ReservationImportMapping $saved): array
    {
        return ColumnScreen::suggest(
            $headers,
            $saved?->columns ?? [],
            config('reservation_import.header_synonyms', []),
            config('reservation_import.canonical_columns', []),
        );
    }

    /**
     * The header row the hotel used last, while the file has that many rows
     * within the choosable range; otherwise the first row.
     */
    public function suggestedHeaderRow(?ReservationImportMapping $saved, int $lastRow): int
    {
        return ColumnScreen::headerRow($saved?->header_row, $lastRow, (int) config('reservation_import.preview_header_rows', 10));
    }
}
