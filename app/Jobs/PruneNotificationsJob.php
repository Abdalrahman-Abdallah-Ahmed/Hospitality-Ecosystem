<?php

namespace App\Jobs;

use App\Enums\QueueLane;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Deletes in-app notifications, and the receipts that kept them to one per
 * event, 90 days after they were created (spec 037, FR-012a), read or not.
 * Plain table deletes: neither table belongs to a hotel scope.
 */
class PruneNotificationsJob implements ShouldQueue
{
    use Queueable;

    public const RETENTION_DAYS = 90;

    private const CHUNK = 1000;

    public int $timeout = 300;

    public function __construct()
    {
        $this->onQueue(QueueLane::DEFAULT->value);
    }

    public function handle(): void
    {
        $cutoff = now()->subDays(self::RETENTION_DAYS);

        foreach (['notifications', 'notification_receipts'] as $table) {
            do {
                $deleted = DB::table($table)
                    ->whereIn('id', DB::table($table)->where('created_at', '<', $cutoff)->limit(self::CHUNK)->select('id'))
                    ->delete();
            } while ($deleted === self::CHUNK);
        }
    }
}
