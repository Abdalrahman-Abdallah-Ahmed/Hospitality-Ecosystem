<?php

namespace App\Support\Import\Reservations;

use App\Models\ReservationImportMapping;
use App\Models\ReservationImportPreview;
use App\Support\Import\ColumnScreen;
use App\Support\Localization\Labels;

/**
 * Builds the column-mapping screen of a preview for one header row (016),
 * from the sheet head stored at upload: the file is never read again.
 */
class ImportPreviewBuilder
{
    /**
     * @return array{header_row: int, rows: list<list<string>>, columns: list<array{position: int, letter: string, header: string, samples: list<string>, suggested_field: ?string}>, data_rows: int, fields: list<array{key: string, label: string, required: bool, guest_identifier: bool}>}
     */
    public function build(ReservationImportPreview $preview, int $headerRow, ?ReservationImportMapping $saved): array
    {
        $head = $preview->head_rows ?? [];

        return [
            'header_row' => $headerRow,
            'rows' => array_slice($head, 0, (int) config('reservation_import.preview_header_rows', 10)),
            'columns' => ColumnScreen::columns(
                $head,
                $headerRow,
                $saved?->columns ?? [],
                config('reservation_import.header_synonyms', []),
                config('reservation_import.canonical_columns', []),
            ),
            'data_rows' => max(0, $preview->last_row - $headerRow),
            'fields' => self::fields(),
        ];
    }

    /**
     * Every field a column can be mapped to, in config order.
     *
     * @return list<array{key: string, label: string, required: bool, guest_identifier: bool}>
     */
    public static function fields(): array
    {
        $required = config('reservation_import.required_columns', []);
        $identifiers = config('reservation_import.guest_identifier_columns', []);

        return array_map(fn (string $key) => [
            'key' => $key,
            'label' => Labels::importField($key),
            'required' => in_array($key, $required, true),
            'guest_identifier' => in_array($key, $identifiers, true),
        ], config('reservation_import.canonical_columns', []));
    }
}
