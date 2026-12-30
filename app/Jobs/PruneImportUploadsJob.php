<?php

namespace App\Jobs;

use App\Enums\ImportUploadStatus;
use App\Enums\QueueLane;
use App\Models\ImportUpload;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Deletes expired import uploads: the file, the sample rows and the result
 * (spec 055). One still being imported is left until it is over.
 *
 * A platform sweep across every hotel, so the tenant scope is lifted on
 * purpose; every step names the row it acts on.
 */
class PruneImportUploadsJob implements ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        $this->onQueue(QueueLane::DEFAULT->value);
    }

    public function handle(): void
    {
        TenantContext::withoutScope(function () {
            ImportUpload::where('expires_at', '<=', now())
                ->whereNotIn('status', ImportUploadStatus::busy())
                ->chunkById(100, function ($uploads) {
                    foreach ($uploads as $upload) {
                        $upload->deleteFile();
                        $upload->delete();
                    }
                });
        });
    }
}
