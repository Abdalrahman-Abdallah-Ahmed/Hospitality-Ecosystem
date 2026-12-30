<?php

namespace App\Support\Import;

use Closure;

/**
 * What is wrong with a column map whatever is imported (016, spec 055). Every
 * problem is reported at once.
 */
class ColumnMapCheck
{
    /**
     * A validated map with integer positions in sheet order, unmapped ones
     * included.
     *
     * @param  array<int|string, ?string>  $columns
     * @return array<int, ?string>
     */
    public static function byPosition(array $columns): array
    {
        $map = [];
        foreach ($columns as $position => $field) {
            $map[(int) $position] = $field;
        }
        ksort($map);

        return $map;
    }

    /** @var list<string> */
    public array $problems = [];

    /** @var array<string, int> field => how many columns it was given */
    public array $mapped = [];

    /**
     * @param  array<int|string, ?string>  $columns  sheet position => field, or null
     * @param  list<string>  $known
     * @param  list<string>  $required
     * @param  Closure(string): string  $label
     */
    public function __construct(array $columns, int $width, array $known, array $required, Closure $label)
    {
        foreach ($columns as $position => $field) {
            if (! ctype_digit((string) $position) || (int) $position >= $width) {
                $this->problems[] = __('The file has no column at position :position.', ['position' => $position]);
            }
            if ($field === null) {
                continue;
            }
            if (! in_array($field, $known, true)) {
                $this->problems[] = __('":field" is not a field this import reads.', ['field' => $field]);

                continue;
            }
            $this->mapped[$field] = ($this->mapped[$field] ?? 0) + 1;
        }

        foreach ($this->mapped as $field => $count) {
            if ($count > 1) {
                $this->problems[] = __(':field is mapped to more than one column.', ['field' => $label($field)]);
            }
        }

        foreach ($required as $field) {
            if (! isset($this->mapped[$field])) {
                $this->problems[] = __('Map a column to :field.', ['field' => $label($field)]);
            }
        }
    }
}
