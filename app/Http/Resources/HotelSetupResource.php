<?php

namespace App\Http\Resources;

use App\Enums\HotelSetupStatus;
use App\Models\HotelSetup;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A hotel's setup state (spec 033). A hotel with no setup row has not been
 * set up and has not dismissed the reminder.
 *
 * @property HotelSetup|null $resource
 */
class HotelSetupResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return self::summary($this->resource);
    }

    /**
     * @return array{status: string, preset: string|null, reminder_dismissed: bool, applied_at: mixed}
     */
    public static function summary(?HotelSetup $setup): array
    {
        return [
            'status' => ($setup?->status ?? HotelSetupStatus::NOT_COMPLETED)->value,
            'preset' => $setup?->preset?->value,
            'reminder_dismissed' => $setup?->reminder_dismissed_at !== null,
            'applied_at' => $setup?->applied_at,
        ];
    }
}
