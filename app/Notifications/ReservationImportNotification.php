<?php

namespace App\Notifications;

use App\Enums\ImportStatus;
use App\Enums\NotificationKind;
use App\Models\ReservationImport;
use App\Notifications\Concerns\RoutedByKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * A reservation import finished (spec 037, N9: inbox only) or stopped (N4:
 * inbox and email), told to the user who uploaded it.
 */
class ReservationImportNotification extends Notification implements ShouldQueue
{
    use Queueable, RoutedByKind;

    private const OUTCOMES = ['imported', 'skipped', 'duplicate', 'invalid', 'unresolved'];

    public bool $deleteWhenMissingModels = true;

    public function __construct(public ReservationImport $import)
    {
        $this->afterCommit();
    }

    public function kind(): NotificationKind
    {
        return $this->import->status === ImportStatus::FAILED ? NotificationKind::IMPORT_FAILED : NotificationKind::IMPORT_COMPLETED;
    }

    public function hotelId(): ?string
    {
        return $this->import->hotel_id;
    }

    public function title(): string
    {
        return $this->isFailure()
            ? __('notifications.import_failed_title')
            : __('notifications.import_completed_title');
    }

    public function body(): string
    {
        if ($this->isFailure()) {
            return __('notifications.import_failed_body', ['file' => $this->import->file_name, 'hotel' => $this->hotelName(), 'reason' => $this->import->failure_reason]);
        }

        $counts = collect($this->counts())->map(fn (int $count, string $outcome) => __("words.import_outcomes.{$outcome}").' '.$count)->implode(', ');

        return __('notifications.import_completed_body', ['file' => $this->import->file_name, 'hotel' => $this->hotelName(), 'counts' => $counts]);
    }

    public function link(): ?array
    {
        return ['resource' => 'reservation-imports', 'id' => $this->import->id];
    }

    public function extra(): array
    {
        return $this->isFailure()
            ? ['failure_reason' => $this->import->failure_reason]
            : ['counts' => $this->counts(), 'dry_run' => $this->import->dry_run];
    }

    private function isFailure(): bool
    {
        return $this->kind() === NotificationKind::IMPORT_FAILED;
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        return collect(self::OUTCOMES)->mapWithKeys(fn (string $outcome) => [$outcome => (int) $this->import->{$outcome}])->all();
    }
}
