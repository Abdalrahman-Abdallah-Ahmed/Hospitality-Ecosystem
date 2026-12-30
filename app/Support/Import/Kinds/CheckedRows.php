<?php

namespace App\Support\Import\Kinds;

use Illuminate\Database\Eloquent\Model;

/**
 * What a check found in a file (spec 055): how many rows would be added,
 * updated, left alone or skipped, everything that is wrong, and the records to
 * write when nothing is.
 */
class CheckedRows
{
    public int $added = 0;

    public int $updated = 0;

    public int $unchanged = 0;

    public int $skipped = 0;

    /** @var list<mixed> what the kind writes, in file order */
    public array $writes = [];

    /** @var array<string, int> counts only one kind has */
    public array $extra = [];

    public ?NameMatcher $names = null;

    /** @var list<array{row: ?int, column: ?string, message: string, limit?: array<string, mixed>}> */
    private array $errors = [];

    /** @var array<int, true> */
    private array $wrongRows = [];

    /** @param array<string, mixed>|null $limit the plan limit that was passed */
    public function error(?int $row, ?string $column, string $message, ?array $limit = null): void
    {
        $this->errors[] = ['row' => $row, 'column' => $column, 'message' => $message, ...($limit ? ['limit' => $limit] : [])];

        if ($row !== null) {
            $this->wrongRows[$row] = true;
        }
    }

    public function isWrong(int $row): bool
    {
        return isset($this->wrongRows[$row]);
    }

    public function hasErrors(): bool
    {
        return $this->errors !== [];
    }

    /** @return list<array{row: ?int, column: ?string, message: string, limit?: array<string, mixed>}> in file order */
    public function errors(): array
    {
        $errors = $this->errors;
        usort($errors, fn (array $a, array $b) => $a['row'] <=> $b['row']);

        return $errors;
    }

    /** Counts a filled record as added, updated or unchanged, and keeps it to be written. */
    public function keep(Model $record): void
    {
        if ($record->exists && ! $record->isDirty()) {
            $this->unchanged++;

            return;
        }

        $record->exists ? $this->updated++ : $this->added++;
        $this->writes[] = $record;
    }

    /** @return array{added: int, updated: int, unchanged: int, skipped: int} */
    public function counts(): array
    {
        return ['added' => $this->added, 'updated' => $this->updated, 'unchanged' => $this->unchanged, 'skipped' => $this->skipped];
    }
}
