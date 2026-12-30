<?php

namespace App\Support\Import;

use App\Models\Hotel;
use App\Models\ImportMatch;
use App\Models\ImportUpload;
use App\Support\Import\Kinds\ImportField;

/**
 * The matching screen of an upload (spec 055), from the rows kept at upload: the
 * file is never read again. It opens as the user last left this upload, then as
 * the hotel last matched a file of this kind.
 */
class ImportScreenBuilder
{
    /**
     * @return array<string, mixed>
     */
    public function build(ImportUpload $upload, ?int $sheet = null, ?int $headerRow = null): array
    {
        $options = $upload->options;
        $match = ImportMatch::of($upload);
        $sheets = $upload->sheets;
        $sheet ??= $options['sheet'] ?? $this->firstSheet($sheets);
        ['rows' => $head, 'last_row' => $lastRow] = $sheets[$sheet];

        $choices = config('imports.header_rows');
        $last = $options !== null && $options['sheet'] === $sheet ? $options['header_row'] : $match?->header_row;
        $headerRow = ColumnScreen::headerRow($headerRow ?? $last, $lastRow, $choices);

        $importer = $upload->kind->importer();
        $fields = $importer->fields();
        $columns = ColumnScreen::columns($head, $headerRow, $match?->columns ?? [], $importer->headings(), array_column($fields, 'key'));

        // The very columns last confirmed on this upload, by position.
        if ($options !== null && $options['sheet'] === $sheet && $options['header_row'] === $headerRow) {
            $columns = array_map(fn (array $column) => [...$column, 'suggested_field' => $options['columns'][$column['position']] ?? null], $columns);
        }

        $hotel = Hotel::findOrFail($upload->hotel_id);

        return [
            'sheets' => array_map(fn (int $index) => [
                'index' => $index,
                'name' => $sheets[$index]['name'] ?: __('Sheet :number', ['number' => $index + 1]),
                'rows' => $sheets[$index]['last_row'],
            ], array_keys($sheets)),
            'sheet' => $sheet,
            'header_row' => $headerRow,
            'data_rows' => max(0, $lastRow - $headerRow),
            'rows' => array_slice($head, 0, $choices),
            'columns' => $columns,
            'fields' => array_map(fn (ImportField $field) => [
                'key' => $field->key,
                'label' => $importer->label($field->key),
                'required' => $field->required,
                'required_for_new' => $field->requiredForNew,
                ...($field->list ? ['options' => $this->options($importer->options($hotel, $field->key))] : []),
            ], $fields),
            'date_order' => $options['date_order'] ?? $match?->date_order,
            'decimal_mark' => $options['decimal_mark'] ?? $match?->decimal_mark,
            // An empty object, not an empty list.
            'defaults' => (object) ($options['defaults'] ?? []),
            'names' => $options['names'] ?? [],
        ];
    }

    /** @param list<array{last_row: int}> $sheets */
    private function firstSheet(array $sheets): int
    {
        foreach ($sheets as $index => $sheet) {
            if (self::fits($sheet)) {
                return $index;
            }
        }

        return 0;
    }

    /**
     * Whether a sheet has rows, and no more than an import takes below the last
     * row that may be its header.
     *
     * @param  array{last_row: int}  $sheet
     */
    public static function fits(array $sheet): bool
    {
        return $sheet['last_row'] > 0 && $sheet['last_row'] <= config('imports.max_rows') + config('imports.header_rows');
    }

    /**
     * @param  array<string, string>  $options
     * @return list<array{value: string, label: string}>
     */
    private function options(array $options): array
    {
        return array_map(fn (string $value) => ['value' => $value, 'label' => $options[$value]], array_map(strval(...), array_keys($options)));
    }
}
