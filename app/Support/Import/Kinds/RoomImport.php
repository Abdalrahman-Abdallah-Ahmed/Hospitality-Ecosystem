<?php

namespace App\Support\Import\Kinds;

use App\Enums\HousekeepingStatusesEnum;
use App\Enums\ImportKind;
use App\Enums\RoomStatusesEnum;
use App\Exceptions\BillingRuleException;
use App\Models\Hotel;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use App\Services\Billing\PlanLimits;
use App\Support\Audit\EventLogger;
use App\Support\Import\Digits;
use Illuminate\Support\Facades\DB;

/**
 * Rooms from a file (spec 055). A row changes the hotel's room with that
 * number, or adds one. The room and housekeeping statuses are never read from a
 * file: a new room is available and clean, an existing one keeps its own.
 */
class RoomImport extends KindImport
{
    public function __construct(private readonly PlanLimits $limits) {}

    public function kind(): string
    {
        return ImportKind::ROOMS->value;
    }

    public function fields(): array
    {
        return [
            new ImportField('room_number', required: true),
            new ImportField('room_type', requiredForNew: true, list: true),
            new ImportField('floor'),
            new ImportField('building'),
        ];
    }

    public function options(Hotel $hotel, string $field): array
    {
        return $this->hotelNames(RoomType::class, $hotel);
    }

    public function check(ImportInput $input): CheckedRows
    {
        $out = new CheckedRows;
        $out->names = $matcher = new NameMatcher('room_type', $this->options($input->hotel, 'room_type'), $input);
        $existing = Room::withoutGlobalScope('hotel')->where('hotel_id', $input->hotel->id)->get()
            ->groupBy(fn (Room $room) => NameMatcher::key(Digits::ascii((string) $room->room_number)));
        $rules = $this->columnRules(Room::class, ['room_number', 'floor', 'building']);

        $numbers = array_map(fn (array $row) => ($number = $this->text($row['room_number'] ?? null)) === null ? null : Digits::ascii($number), $input->rows);
        $keys = array_map(fn (?string $number) => $number === null ? null : NameMatcher::key($number), $numbers);
        $this->refuseRepeated($out, $keys, 'room_number', __('This room number is in the file more than once.'));

        foreach ($input->rows as $row => $cells) {
            $values = array_filter([
                'room_number' => $numbers[$row],
                'floor' => ($floor = $this->text($cells['floor'] ?? null)) === null ? null : Digits::ascii($floor),
                'building' => $this->text($cells['building'] ?? null),
            ], fn (?string $value) => $value !== null);
            $this->validate($out, $row, $values, $rules);

            $typeName = $this->text($cells['room_type'] ?? null);
            $typeId = $input->defaults['room_type'] ?? null;
            if ($typeName !== null && ($typeId = $matcher->match($typeName)) === null) {
                $out->error($row, 'room_type', __('There is no single room type called ":name". Match it to one of yours, or add it first.', ['name' => $typeName]));
            }
            if ($typeId !== null) {
                $values['room_type_id'] = $typeId;
            }

            if ($keys[$row] === null) {
                $out->error($row, 'room_number', __('Enter the room number.'));

                continue;
            }

            $this->decide($out, $row, $values, $existing->get($keys[$row])?->all() ?? [], $typeName, $input->hotel);
        }

        $this->checkPlanLimit($out, $input->hotel);

        return $out;
    }

    public function write(Hotel $hotel, User $user, CheckedRows $rows): array
    {
        Room::recountingOnce($hotel, function () use ($rows) {
            foreach ($rows->writes as $room) {
                $room->save();
            }
        });

        EventLogger::record($hotel, 'rooms_imported', changes: $rows->counts());

        return [];
    }

    /**
     * @param  array<string, string>  $values
     * @param  list<Room>  $existing  the hotel's rooms with this number
     */
    private function decide(CheckedRows $out, int $row, array $values, array $existing, ?string $typeName, Hotel $hotel): void
    {
        if (count($existing) > 1) {
            $out->error($row, 'room_number', __('Your hotel has more than one room with this number, so the row could mean either.'));
        } elseif ($existing === [] && ! isset($values['room_type_id']) && $typeName === null) {
            $out->error($row, 'room_type', __('A new room needs a room type.'));
        }

        if ($out->isWrong($row)) {
            return;
        }

        if ($existing !== []) {
            // The number is how the room was found, so its own spelling stays.
            unset($values['room_number']);
        }

        $out->keep(isset($existing[0]) ? $existing[0]->fill($values) : new Room([
            ...$values,
            'hotel_id' => $hotel->id,
            'status' => RoomStatusesEnum::AVAILABLE,
            'housekeeping_status' => HousekeepingStatusesEnum::CLEAN,
        ]));
    }

    private function checkPlanLimit(CheckedRows $out, Hotel $hotel): void
    {
        try {
            // The lock it takes on the subscription needs a transaction; an
            // import's own keeps it until the rooms are saved.
            DB::transaction(fn () => $this->limits->assertCanAddRooms($hotel, $out->added));
        } catch (BillingRuleException $e) {
            $out->error(null, null, $e->getMessage(), $e->extra);
        }
    }
}
