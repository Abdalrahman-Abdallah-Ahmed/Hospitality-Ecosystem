<?php

namespace App\Http\Requests;

use App\Enums\ImportDateOrder;
use App\Enums\ImportDecimalMark;
use App\Http\Requests\Concerns\FindsImportUpload;
use App\Models\Hotel;
use App\Support\Import\ColumnMapCheck;
use App\Support\Import\ColumnScreen;
use App\Support\Import\Kinds\ImportField;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * How to read an uploaded file, for a check and for an import (spec 055). Every
 * problem with the match is reported at once, under `columns`, and nothing is
 * remembered until the whole request is valid.
 */
class RunImportRequest extends FormRequest
{
    use FindsImportUpload;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->sheetRules(),
            // Sheet position => field, or null to leave the column unread.
            'columns' => ['present', 'array'],
            'columns.*' => ['nullable', 'string'],
            'defaults' => ['nullable', 'array'],
            'defaults.*' => ['nullable', 'string'],
            // A list, not an object: a name may hold a dot, which validation reads as nesting.
            'names' => ['nullable', 'list', 'max:'.config('imports.max_rows')],
            'names.*.field' => ['required', 'string'],
            'names.*.name' => ['required', 'string'],
            'names.*.value' => ['present', 'nullable', 'string'],
            'date_order' => ['nullable', Rule::enum(ImportDateOrder::class)],
            'decimal_mark' => ['nullable', Rule::enum(ImportDecimalMark::class)->except(ImportDecimalMark::AUTO)],
        ];
    }

    /**
     * @return list<callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isEmpty() && $this->checkRows($validator)) {
                $this->checkMatch($validator);
            }
        }];
    }

    /**
     * The choices as the upload keeps them.
     *
     * @return array{sheet: int, header_row: int, columns: array<int, ?string>, defaults: array<string, string>, names: list<array{field: string, name: string, value: ?string}>, date_order: ?string, decimal_mark: ?string}
     */
    public function options(): array
    {
        return [
            'sheet' => $this->integer('sheet'),
            'header_row' => $this->headerRow(),
            'columns' => ColumnMapCheck::byPosition($this->validated('columns')),
            'defaults' => array_filter($this->validated('defaults') ?? [], fn (?string $value) => $value !== null),
            'names' => array_map(fn (array $match) => ['field' => $match['field'], 'name' => $match['name'], 'value' => $match['value']], $this->validated('names') ?? []),
            'date_order' => $this->validated('date_order'),
            'decimal_mark' => $this->validated('decimal_mark'),
        ];
    }

    private function headerRow(): int
    {
        return $this->integer('header_row', 1) ?: 1;
    }

    private function checkRows(Validator $validator): bool
    {
        $last = $this->upload()->sheets[$this->integer('sheet')]['last_row'];
        $max = config('imports.max_rows');

        if ($this->headerRow() > $last) {
            $validator->errors()->add('header_row', trans_choice('The file has only :count rows.', $last));
        } elseif ($last - $this->headerRow() > $max) {
            $validator->errors()->add('sheet', __('The file has more than :max rows. Split it and upload each part.', ['max' => number_format($max)]));
        }

        return $validator->errors()->isEmpty();
    }

    private function checkMatch(Validator $validator): void
    {
        $upload = $this->upload();
        $importer = $upload->kind->importer();
        $fields = collect($importer->fields())->keyBy('key');
        $defaults = array_filter($this->input('defaults') ?? [], fn (?string $value) => $value !== null);
        $hotel = Hotel::findOrFail($upload->hotel_id);
        $options = $fields->filter(fn (ImportField $field) => $field->list)->map(fn (ImportField $field) => $importer->options($hotel, $field->key));

        $check = new ColumnMapCheck(
            $this->input('columns'),
            ColumnScreen::width($upload->sheets[$this->integer('sheet')]['rows'], $this->headerRow()),
            $fields->keys()->all(),
            $fields->filter(fn (ImportField $field) => $field->required && ! isset($defaults[$field->key]))->keys()->all(),
            $importer->label(...),
        );

        foreach ([...$check->problems, ...$importer->mapProblems(array_keys($check->mapped))] as $problem) {
            $validator->errors()->add('columns', $problem);
        }

        foreach ($defaults as $field => $value) {
            if (! isset($options[$field][$value])) {
                $validator->errors()->add("defaults.{$field}", __('Choose one of the values offered for :field.', ['field' => $importer->label((string) $field)]));
            } elseif (isset($check->mapped[$field])) {
                $validator->errors()->add("defaults.{$field}", __('Choose a column for :field or one value for the whole file, not both.', ['field' => $importer->label($field)]));
            }
        }

        foreach ($this->input('names') ?? [] as $i => $match) {
            if (! isset($options[$match['field']]) || ($match['value'] !== null && ! isset($options[$match['field']][$match['value']]))) {
                $validator->errors()->add("names.{$i}.value", __('Choose one of the values offered for :field.', ['field' => $importer->label($match['field'])]));
            }
        }
    }
}
