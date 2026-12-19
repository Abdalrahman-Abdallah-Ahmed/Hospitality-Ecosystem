<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Contracts\ActionKind;
use App\Ai\Tools\Contracts\Performs;
use App\Ai\Tools\Contracts\WritesData;
use App\Enums\HousekeepingStatusesEnum;
use App\Enums\RoomStatusesEnum;
use App\Exceptions\BillingRuleException;
use App\Models\Hotel;
use App\Models\Room;
use App\Models\RoomType;
use App\Services\Billing\PlanLimits;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

#[Performs(ActionKind::UPDATE)]
class CreateRoomTool implements Tool, WritesData
{
    public function __construct(
        private readonly Hotel $hotel,
    ) {}

    public function description(): Stringable|string
    {
        return 'Add a room to this hotel. Use it when the admin describes a room that should exist in the system — a new room, or one that was never entered. Room numbers are unique within the hotel.';
    }

    public function handle(Request $request): Stringable|string
    {
        $roomNumber = $request->string('room_number')->trim()->toString();

        if ($roomNumber === '') {
            return 'A room number is required.';
        }

        // rooms has a unique index on (hotel_id, room_number). Checking first
        // turns a duplicate into a sentence the model can relay, instead of a
        // database exception that ends the conversation.
        $existing = Room::withoutGlobalScope('hotel')
            ->where('hotel_id', $this->hotel->id)
            ->where('room_number', $roomNumber)
            ->first();

        if ($existing) {
            return "Room {$roomNumber} already exists in this hotel (room id: {$existing->id}). Nothing was created.";
        }

        $roomType = RoomType::resolveFor($this->hotel->id, $request->string('room_type')->toString());

        // The plan's room limit (spec 044), checked and kept under the account
        // lock in one transaction: the agent is told, nothing is created.
        try {
            $room = DB::transaction(function () use ($roomNumber, $roomType, $request) {
                app(PlanLimits::class)->assertCanAddRooms($this->hotel);

                return Room::create([
                    'hotel_id' => $this->hotel->id,
                    'room_number' => $roomNumber,
                    'room_type_id' => $roomType->id,
                    'floor' => $request->filled('floor') ? $request->integer('floor') : null,
                    // A new room is available and clean. Out of order has its own
                    // action (with a reason), so the tool does not set it.
                    'status' => RoomStatusesEnum::AVAILABLE,
                    'housekeeping_status' => HousekeepingStatusesEnum::CLEAN,
                ]);
            });
        } catch (BillingRuleException $e) {
            return $e->getMessage().' Nothing was created.';
        }

        return "Room {$room->room_number} created (room id: {$room->id}), type {$roomType->name}, status {$room->status->value}.";
    }

    public function schema(JsonSchema $schema): array
    {
        $roomTypeNames = RoomType::where('hotel_id', $this->hotel->id)
            ->pluck('name')
            ->toArray();

        return [
            'room_number' => $schema->string()
                ->description('The room number, unique within this hotel (e.g. "203").')
                ->required(),
            'room_type' => $schema->string()
                ->description('The room type name, ideally one of: '.(implode(', ', $roomTypeNames) ?: 'none yet').'. A new name creates that type; leave empty for the hotel\'s default type.'),
            'floor' => $schema->integer()->description('Which floor the room is on, if mentioned.'),
        ];
    }
}
