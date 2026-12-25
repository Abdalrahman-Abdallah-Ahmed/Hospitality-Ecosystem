<?php

namespace App\Models\Concerns;

use App\Support\Audit\EventLogger;

/**
 * Automatically writes an entry to the audit trail (`event_log`) on every
 * create, update, and delete of the model, so nobody has to remember to log
 * a change by hand.
 *
 * A model using this trait MUST define eventLoggedAttributes() — the explicit
 * allow-list of columns whose changes are safe to record. It is an allow-list
 * on purpose: a block-list eventually misses a newly added sensitive field.
 */
trait RecordsEvents
{
    public static function bootRecordsEvents(): void
    {
        static::created(function ($model): void {
            if ($model->skipsEventLog('created')) {
                return;
            }

            EventLogger::record($model, 'created', $model->loggedChangeSet(withFrom: false));
        });

        static::updated(function ($model): void {
            $changes = $model->loggedChangeSet(withFrom: true);
            $named = array_values(array_intersect(array_keys($model->getChanges()), $model->eventNameOnlyAttributes()));

            if (($changes === [] && $named === []) || $model->skipsEventLog('updated')) {
                return;
            }

            EventLogger::record($model, $model->eventVerbFor('updated'), $changes, context: $named ? ['changed_fields' => $named] : []);
        });

        static::deleted(function ($model): void {
            if ($model->skipsEventLog('deleted')) {
                return;
            }

            EventLogger::record($model, 'deleted');
        });
    }

    /**
     * The columns whose changes are recorded in `event_log.changes`. Override
     * per model; never include id, timestamps, deleted_at, hashes, or tokens.
     *
     * @return array<int, string>
     */
    abstract public function eventLoggedAttributes(): array;

    /**
     * Columns whose change is recorded by name only, never the value: secrets
     * and long text (spec 050).
     *
     * @return list<string>
     */
    public function eventNameOnlyAttributes(): array
    {
        return [];
    }

    /**
     * The readable name the log keeps with an entry, so it survives the
     * record (spec 050). Built from the record's own loaded columns, never a
     * query, and never from text the AI or a guest wrote.
     */
    public function eventLogName(): ?string
    {
        return null;
    }

    /**
     * Logged columns whose values the unified log must not show for this
     * record: text written by the AI or a guest (spec 050, FR-019).
     *
     * @return list<string>
     */
    public function eventHiddenFields(): array
    {
        return [];
    }

    /**
     * Whether another entry already stands for this change, so recording it
     * here would list it twice.
     */
    public function skipsEventLog(string $verb): bool
    {
        return false;
    }

    /**
     * The event verb for an update. Override to map a status transition to a
     * named event (see Stay). Default: the verb unchanged.
     */
    public function eventVerbFor(string $verb): string
    {
        return $verb;
    }

    /**
     * The allow-listed subset of what just changed, shaped as
     * { field: { from, to } } (or { field: { to } } on create), values
     * normalised for JSON.
     *
     * @return array<string, array<string, mixed>>
     */
    public function loggedChangeSet(bool $withFrom): array
    {
        $allowed = array_flip($this->eventLoggedAttributes());
        $changed = array_intersect_key($this->getChanges(), $allowed);

        $set = [];

        foreach ($changed as $key => $value) {
            $entry = ['to' => EventLogger::normalize($value)];

            if ($withFrom) {
                $entry['from'] = EventLogger::normalize($this->getOriginal($key));
            }

            $set[$key] = $entry;
        }

        return $set;
    }
}
