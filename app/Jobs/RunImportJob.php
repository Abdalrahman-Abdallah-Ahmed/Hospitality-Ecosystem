<?php

namespace App\Jobs;

use App\Contracts\HasHotel;
use App\Enums\QueueLane;
use App\Exceptions\HotelSuspended;
use App\Jobs\Concerns\SkipsWhenHotelSuspended;
use App\Models\Hotel;
use App\Models\ImportUpload;
use App\Services\Imports\ImportRunner;
use App\Support\Audit\EventLogger;
use App\Support\Localization\Locale;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Imports an uploaded file of rooms, activities or sales (spec 055), in the name
 * and language of whoever pressed Import. Everything is saved in one transaction
 * with the upload's own state, so a retry never saves anything twice.
 */
class RunImportJob implements HasHotel, ShouldQueue
{
    use Queueable, SkipsWhenHotelSuspended;

    public int $tries = 3;

    public int $timeout = 300;

    public bool $failOnTimeout = true;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public string $uploadId)
    {
        // Imports run in their own lane, one at a time (spec 017 FR-020).
        $this->onQueue(QueueLane::IMPORTS->value);
    }

    /**
     * Checked when the job starts: a suspended hotel's job doesn't run (spec 024).
     */
    public function hotelId(): ?string
    {
        return ImportUpload::withoutGlobalScope('hotel')->whereKey($this->uploadId)->value('hotel_id');
    }

    public function handle(ImportRunner $runner): void
    {
        $this->forUpload(function (ImportUpload $upload) use ($runner) {
            $user = $upload->importer;

            if (! $user) {
                $runner->fail($upload, __('The person who started this import no longer has an account. Import the file again.'));

                return;
            }

            EventLogger::actingAs($user, fn () => $runner->import($upload, $user));
        });
    }

    public function failed(?Throwable $exception): void
    {
        $this->forUpload(function (ImportUpload $upload) use ($exception) {
            if (! $exception instanceof HotelSuspended) {
                Log::error('Import job failed.', ['import_upload_id' => $upload->id, 'exception' => $exception]);
            }

            app(ImportRunner::class)->fail($upload, $exception instanceof HotelSuspended
                ? __('This hotel is suspended, so nothing was imported.')
                : __('The import stopped because of an unexpected error. Nothing was saved. It has been logged; try again.'));
        });
    }

    /**
     * Runs the work in the upload's hotel, unless the import is already over.
     *
     * @param  Closure(ImportUpload): void  $work
     */
    private function forUpload(Closure $work): void
    {
        // Unscoped on purpose: found by id before its hotel is known; the work itself runs in runForHotel.
        $upload = TenantContext::withoutScope(fn () => ImportUpload::find($this->uploadId));

        if (! $upload?->status->isBusy()) {
            return;
        }

        TenantContext::runForHotel($upload->hotel_id, fn () => Locale::as(
            $upload->importer?->preferredLocale() ?? Locale::forHotel(Hotel::withTrashed()->findOrFail($upload->hotel_id)),
            fn () => $work($upload),
        ));
    }
}
