<?php

namespace App\Http\Resources\Superadmin;

use App\Http\Resources\EventLogEntryResource as HotelEventLogEntryResource;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * One entry of the platform log (spec 054): the hotel log's entry with the
 * account it concerns, without what no platform event has.
 */
class EventLogEntryResource extends HotelEventLogEntryResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...Arr::except(parent::toArray($request), ['ai', 'account_wide', 'changed_fields', 'hidden_fields', 'subject.history_url']),
            'account' => $this->account?->only(['id', 'name']),
        ];
    }

    /** Super admins see each other's address. */
    protected function hidesActorIp(): bool
    {
        return false;
    }
}
