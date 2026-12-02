<?php

namespace App\Models\Concerns;

use App\Exceptions\DomainRuleException;

/**
 * Refuses changes to a record once it is frozen (spec 034): published
 * catalogue entries, billing periods and orders are evidence, so a correction
 * is a new row, never an edit.
 *
 * A model frozen from creation needs nothing more. One frozen only from some
 * point (a published plan version) overrides isFrozen(); one that keeps a few
 * columns writable (an order being marked paid) overrides writableWhenFrozen().
 */
trait Freezable
{
    protected static function bootFreezable(): void
    {
        static::updating(function (self $model): void {
            if (! $model->isFrozen()) {
                return;
            }

            $changed = array_diff(
                array_keys($model->getDirty()),
                [...$model->writableWhenFrozen(), $model->getUpdatedAtColumn()],
            );

            if ($changed !== []) {
                throw new DomainRuleException(__('billing.published'), 422);
            }
        });
    }

    /** Whether the stored row is frozen. Reads the original, not the change. */
    protected function isFrozen(): bool
    {
        return true;
    }

    /** @return list<string> */
    protected function writableWhenFrozen(): array
    {
        return [];
    }
}
