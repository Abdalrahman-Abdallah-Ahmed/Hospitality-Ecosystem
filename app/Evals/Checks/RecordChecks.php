<?php

namespace App\Evals\Checks;

use App\Evals\Cases\EvalCase;
use App\Evals\Fixtures\FixtureRefs;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * Checks on the records after the last turn (spec 040, FR-012), read in the
 * case's hotel like any of its staff would see them.
 *
 * In `where`, a value naming a fixture ref matches that record's id, and its
 * key gets "_id" ("guest: lina" is guest_id = lina's id).
 */
class RecordChecks implements Check
{
    /**
     * @param  array<string, mixed>  $spec
     */
    public function __construct(private readonly array $spec) {}

    public function grade(EvalCase $case, array $turns, FixtureRefs $refs): CheckResult
    {
        $model = $this->spec['model'];
        $hotel = $refs->hotel($case->hotelRef());

        return TenantContext::runForHotel($hotel->id, function () use ($model, $refs) {
            $query = $this->query($model, $refs);
            $where = TurnCheck::show($this->spec['where'] ?? []);

            if ($this->spec['type'] === 'record_count') {
                $count = $query->count();

                return new CheckResult('record_count', null, $count === (int) $this->spec['equals'], "{$this->spec['equals']} {$model} record(s) where {$where}", "{$count} found");
            }

            $exists = $query->exists();
            $observed = $exists ? 'found' : $this->observed($model, $refs);

            return new CheckResult('record', null, $exists, ($this->spec['ref'] ?? "a {$model}")." with {$where}", $observed);
        });
    }

    private function query(string $model, FixtureRefs $refs): Builder
    {
        $class = CheckTypes::MODELS[$model];
        $query = $class::query()->where(CheckTypes::MODEL_SCOPES[$model] ?? []);

        if (isset($this->spec['ref'])) {
            $query->whereKey($refs->id($this->spec['ref']));
        }

        foreach ((array) ($this->spec['where'] ?? []) as $column => $value) {
            if (is_string($value) && $refs->has($value)) {
                $query->where(str_ends_with($column, '_id') ? $column : $column.'_id', $refs->id($value));
            } elseif ($value === null) {
                $query->whereNull($column);
            } else {
                $query->where($column, $value);
            }
        }

        return $query;
    }

    /**
     * What the record named by ref looks like instead, for the failure message.
     */
    private function observed(string $model, FixtureRefs $refs): string
    {
        if (! isset($this->spec['ref'])) {
            return 'none';
        }

        $record = CheckTypes::MODELS[$model]::query()->whereKey($refs->id($this->spec['ref']))->first();

        if (! $record) {
            return 'the record is gone';
        }

        return TurnCheck::show(collect(array_keys((array) ($this->spec['where'] ?? [])))
            ->mapWithKeys(fn (string $column) => [$column => TurnCheck::plain($record->getAttribute($column))])
            ->all());
    }
}
