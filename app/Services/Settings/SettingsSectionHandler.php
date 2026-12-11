<?php

namespace App\Services\Settings;

use App\Models\Hotel;
use App\Models\HotelGroup;

/**
 * A section's own rules on top of the catalogue's (spec 039); both hooks do nothing unless a section overrides them: checks that need
 * the database or the merged result, and side effects of a change.
 */
abstract class SettingsSectionHandler
{
    /**
     * Called inside the write's transaction, before anything is stored. May
     * adjust the values and throws a ValidationException to refuse them.
     *
     * @param  array<string, mixed>  $values  the fields sent
     * @param  array<string, mixed>  $next  each sent field's value after the write (objects merged)
     * @return array<string, mixed> the values to store
     */
    public function before(Hotel|HotelGroup $subject, array $values, array $next): array
    {
        return $values;
    }

    /**
     * Called inside the transaction after storing, with the changed fields.
     *
     * @param  array<string, array{from: mixed, to: mixed}>  $changes
     */
    public function after(Hotel|HotelGroup $subject, array $changes): void {}

    /**
     * The section's values that are kept outside the `settings` JSON and its
     * columns (a voucher template's default flag), so the writer can audit a
     * change to them like any other.
     *
     * @return array<string, mixed>
     */
    public function derived(Hotel|HotelGroup $subject): array
    {
        return [];
    }
}
