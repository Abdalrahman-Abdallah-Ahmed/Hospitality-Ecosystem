<?php

namespace App\Support\Import\Kinds;

use App\Models\Hotel;
use App\Models\User;
use App\Support\Import\Digits;
use App\Support\Import\SheetReader;
use App\Support\Localization\Labels;
use App\Support\Localization\Locale;
use App\Support\Localization\Words;
use App\Support\RequestRules\ModelColumnRules;
use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;

/**
 * One kind of record a file can hold (spec 055). A kind says which fields it
 * has, checks rows without saving anything, and writes the checked rows; the
 * upload, matching, transaction and result are the same for all.
 */
abstract class KindImport
{
    /** @var array<class-string, array<string, BackedEnum>> */
    private array $enumNames = [];

    /** @return list<ImportField> in the order the screen shows them */
    abstract public function fields(): array;

    /**
     * What may be chosen for a list field: value => label.
     *
     * @return array<string, string>
     */
    abstract public function options(Hotel $hotel, string $field): array;

    /** Checks every row and saves nothing. The hotel's data is loaded once for the file. */
    abstract public function check(ImportInput $input): CheckedRows;

    /**
     * Writes what check() prepared and records the one event of this import.
     * Runs inside the import's transaction.
     *
     * @return array<string, int> counts known only after writing
     */
    abstract public function write(Hotel $hotel, User $user, CheckedRows $rows): array;

    /**
     * What is wrong with a match beyond the usual rules.
     *
     * @param  list<string>  $mapped
     * @return list<string>
     */
    public function mapProblems(array $mapped): array
    {
        return [];
    }

    /**
     * Known headings => field, as SheetReader::normalizeHeader() returns them.
     *
     * @return array<string, string>
     */
    public function headings(): array
    {
        $headings = config("imports.headings.{$this->kind()}", []);

        // The screen's own labels are known headings too, in each language.
        foreach (Locale::SUPPORTED as $locale) {
            foreach ($this->fields() as $field) {
                $headings[SheetReader::normalizeHeader(Locale::as($locale, fn () => $this->label($field->key)))] ??= $field->key;
            }
        }

        return $headings;
    }

    abstract public function kind(): string;

    public function label(string $field): string
    {
        return Labels::importColumn($this->kind(), $field);
    }

    /**
     * The hotel's records of a named kind, for options().
     *
     * @param  class-string<Model>  $model
     * @return array<string, string>
     */
    protected function hotelNames(string $model, Hotel $hotel): array
    {
        return $model::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->orderBy('name')->pluck('name', 'id')->all();
    }

    /** A cell as text. A whole number loses the ".0" a spreadsheet may give it. */
    protected function text(mixed $raw): ?string
    {
        if (is_float($raw) && floor($raw) === $raw && abs($raw) < 1e15) {
            $raw = number_format($raw, 0, '', '');
        }

        $value = trim((string) $raw);

        return $value === '' ? null : $value;
    }

    /** A whole number, or the text as written for the rules to refuse. */
    protected function integer(mixed $raw): int|string|null
    {
        $value = $this->text($raw);

        return $value !== null && ctype_digit($ascii = Digits::ascii($value)) && strlen($ascii) < 10 ? (int) $ascii : $value;
    }

    /**
     * An enum's case from its code or its name in either language; null, with
     * the accepted ones named, for anything else.
     *
     * @param  class-string<BackedEnum>  $enum
     */
    protected function choice(CheckedRows $out, int $row, string $field, string $enum, mixed $raw): ?string
    {
        $case = ($this->enumNames[$enum] ??= self::enumNames($enum))[SheetReader::normalizeHeader($raw)] ?? null;

        if ($case === null) {
            $out->error($row, $field, __(':field must be one of: :choices.', [
                'field' => $this->label($field),
                'choices' => Words::list(array_map(fn (BackedEnum $case) => Words::codeOr($case->value, Labels::enum($case)), $enum::cases())),
            ]));
        }

        return $case?->value;
    }

    /**
     * Every way an enum's cases may be written: the code, or the name in
     * either language.
     *
     * @param  class-string<BackedEnum>  $enum
     * @return array<string, BackedEnum>
     */
    public static function enumNames(string $enum): array
    {
        $names = [];

        foreach ($enum::cases() as $case) {
            $names[$case->value] = $case;

            foreach (Locale::SUPPORTED as $locale) {
                $names[SheetReader::normalizeHeader(Locale::as($locale, fn () => Labels::enum($case)))] = $case;
            }
        }

        return $names;
    }

    /**
     * The rules a value typed by hand has to pass, from the table's columns.
     * Rules that ask the database are left out: they would run once per row,
     * and names and duplicates are resolved for the whole file.
     *
     * @param  class-string  $model
     * @param  list<string>  $columns
     * @return array<string, list<mixed>>
     */
    protected function columnRules(string $model, array $columns): array
    {
        return array_map(
            fn (array $rules) => array_values(array_filter($rules, fn (mixed $rule) => is_string($rule) && $rule !== 'required' && ! preg_match('/^(exists|unique):/', $rule))),
            array_intersect_key(ModelColumnRules::forCreate($model), array_flip($columns)),
        );
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, list<mixed>>  $rules
     */
    protected function validate(CheckedRows $out, int $row, array $values, array $rules): void
    {
        // A null was never given, or was refused already.
        $values = array_filter($values, fn (mixed $value) => $value !== null);
        $rules = array_intersect_key($rules, $values);
        $names = [];
        foreach ($rules as $field => $_) {
            $names[$field] = $this->label($field);
        }

        foreach (Validator::make($values, $rules, [], $names)->errors()->messages() as $field => $messages) {
            $out->error($row, $field, $messages[0]);
        }
    }

    /**
     * Reports every row whose key is in the file more than once.
     *
     * @param  array<int, ?string>  $keys  row => key
     * @param  string|Closure(string): string  $message
     */
    protected function refuseRepeated(CheckedRows $out, array $keys, string $field, string|Closure $message): void
    {
        $counts = array_count_values(array_filter($keys, fn (?string $key) => $key !== null));

        foreach ($keys as $row => $key) {
            if ($key !== null && $counts[$key] > 1) {
                $out->error($row, $field, is_string($message) ? $message : $message($key));
            }
        }
    }
}
