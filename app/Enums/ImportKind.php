<?php

namespace App\Enums;

use App\Support\Import\Kinds\ActivityImport;
use App\Support\Import\Kinds\KindImport;
use App\Support\Import\Kinds\RoomImport;
use App\Support\Import\Kinds\SaleImport;

/**
 * What a file can be imported as through /api/imports (spec 055). Reservations
 * have an import of their own.
 */
enum ImportKind: string
{
    case ROOMS = 'rooms';
    case ACTIVITIES = 'activities';
    case SALES = 'sales';

    /**
     * Every one of these is needed: an import of rooms or activities both adds
     * and changes records.
     *
     * @return list<Permission>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::ROOMS => [Permission::ROOMS_CREATE, Permission::ROOMS_UPDATE],
            self::ACTIVITIES => [Permission::ACTIVITIES_CREATE, Permission::ACTIVITIES_UPDATE],
            self::SALES => [Permission::SALES_ADD],
        };
    }

    public function importer(): KindImport
    {
        return app(match ($this) {
            self::ROOMS => RoomImport::class,
            self::ACTIVITIES => ActivityImport::class,
            self::SALES => SaleImport::class,
        });
    }
}
