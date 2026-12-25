<?php

namespace App\Models\Concerns;

use App\Models\Hotel;
use App\Support\Audit\EventLogger;
use Illuminate\Support\Facades\Auth;

/**
 * For a record the platform also writes (spec 050, FR-015): changes made on
 * the hotel side are recorded, by a person, the AI or an impersonation
 * session. What a super admin does from the platform side stays in the
 * platform's own events, which no hotel sees.
 */
trait RecordsHotelSideEvents
{
    use RecordsEvents;

    /**
     * Set while a delete is in progress: the hotel settings it will clear.
     *
     * @var array<string, array{from: string, to: null}>
     */
    private array $hotelSettingsBeingCleared = [];

    private ?Hotel $hotelBeingCleared = null;

    public static function bootRecordsHotelSideEvents(): void
    {
        // Read before the row goes: the database clears these itself, and no
        // Hotel model event fires for that.
        static::deleting(function ($model): void {
            $columns = $model->hotelSettingsClearedOnDelete();

            if ($columns === []) {
                return;
            }

            $model->hotelBeingCleared = Hotel::find($model->getAttribute('hotel_id'));

            foreach ($model->hotelBeingCleared?->only($columns) ?? [] as $column => $value) {
                if ($value === $model->getKey()) {
                    $model->hotelSettingsBeingCleared[$column] = ['from' => $value, 'to' => null];
                }
            }
        });

        static::deleted(function ($model): void {
            if ($model->hotelSettingsBeingCleared !== [] && ! $model->skipsEventLog('deleted')) {
                EventLogger::record($model->hotelBeingCleared, 'updated', $model->hotelSettingsBeingCleared);
            }
        });
    }

    public function skipsEventLog(string $verb): bool
    {
        return $this->writtenFromPlatform();
    }

    /**
     * A super admin's own request; a session acts as the hotel user.
     */
    protected function writtenFromPlatform(): bool
    {
        return Auth::hasUser() && Auth::user()->isSuperAdmin();
    }

    /**
     * The hotel settings columns that point at this record, which its deletion
     * clears through a foreign key.
     *
     * @return list<string>
     */
    protected function hotelSettingsClearedOnDelete(): array
    {
        return [];
    }
}
