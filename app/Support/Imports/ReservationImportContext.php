<?php

namespace App\Support\Imports;

/**
 * Whether the reservations being saved come from a reservation import
 * (spec 039, FR-051): an import never sends automatic voucher emails, since it
 * brings in history, not new confirmations. Process-static, so tests reset it
 * in TestCase like TenantContext.
 */
final class ReservationImportContext
{
    private static bool $running = false;

    public static function run(callable $callback): mixed
    {
        $previous = self::$running;
        self::$running = true;

        try {
            return $callback();
        } finally {
            self::$running = $previous;
        }
    }

    public static function running(): bool
    {
        return self::$running;
    }

    public static function reset(): void
    {
        self::$running = false;
    }
}
