<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Contracts\ActionKind;
use App\Ai\Tools\Contracts\Performs;
use App\Ai\Tools\Contracts\WritesData;
use App\Enums\Permission;
use App\Enums\ReservationStatus;
use App\Models\Hotel;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use App\Services\CreationNotificationService;
use App\Support\Audit\EventLogger;
use App\Support\Import\Digits;
use App\Support\PhoneNormalizer;
use App\Support\PhoneNumber;
use App\Support\Reservations\ReservationCreator;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * Books a reservation by room type and quantity for the Admin AI, through the
 * same ReservationCreator as the staff API, with its writes audited as the AI
 * agent. It cannot override the party-capacity check or the availability
 * guard: a shortfall comes back to the model as the readable message.
 *
 * It has no permission check of its own: it relies on AdminAdvisorAgent being
 * admin-only. Any future agent that is not admin-only must check
 * reservations.create before offering it.
 */
#[Performs(ActionKind::BOOKING)]
class CreateReservationTool implements Tool, WritesData
{
    public function __construct(
        private readonly Hotel $hotel,
        private readonly ?User $user = null,
    ) {}

    /**
     * Get the description of the tool's purpose.
     */
    /** The fewest digits a real phone number has. */
    private const MIN_PHONE_DIGITS = 7;

    public function description(): Stringable|string
    {
        return 'Create a reservation for this hotel by room type and quantity (e.g. 2 × Deluxe), optionally '
            .'with a specific room number per room. Matches the guest by phone number, creating a new guest '
            .'record if none exists yet.';
    }

    /**
     * Execute the tool.
     */
    public function handle(Request $request): Stringable|string
    {
        // The guest is found or created by this number, so it must be one: a
        // model missing it sent a placeholder ("unknown") and the tool made a
        // guest with that as their phone (spec 042 evaluation, 2026-12-14).
        if (strlen((string) PhoneNumber::digits(Digits::ascii($request->string('guest_phone')->toString()))) < self::MIN_PHONE_DIGITS) {
            return "Not done: guest_phone must be the guest's real phone number. Ask the admin for it; nothing was created.";
        }

        // The number is found or saved as a full one: refuse what cannot be completed (spec 047).
        try {
            PhoneNormalizer::requireFull(Digits::ascii($request->string('guest_phone')->toString()), $this->hotel->phoneCountry(), 'guest_phone');
        } catch (ValidationException $e) {
            return 'Not done: '.$e->errors()['guest_phone'][0].' Nothing was created.';
        }

        $lines = $this->lines($request);

        if (is_string($lines)) {
            return $lines;
        }

        // A code from the booking platform identifies the reservation: one
        // already on file is reported, not booked twice (SPEC-055 R9).
        $code = trim($request->string('reservation_code')->toString());

        if ($code !== '' && ReservationCreator::isReservationIdInUse($this->hotel->id, $code)) {
            return json_encode([
                'ok' => false,
                'exists' => ['code' => $code],
                'message' => "Already exists: reservation {$code} is already on file; nothing was created.",
            ]);
        }

        // Arrivals go through the check-in tool and its rules (FR-020a).
        $status = $request->string('status')->toString() ?: ReservationStatus::PENDING->value;

        if (! in_array($status, [ReservationStatus::PENDING->value, ReservationStatus::CONFIRMED->value], true)) {
            return 'I can only create pending or confirmed reservations; check guests in with the check-in tool.';
        }

        try {
            $reservation = DB::transaction(fn () => EventLogger::asAiAgent(function () use ($request, $lines, $status, $code) {
                $guest = ReservationCreator::findOrCreateGuest($this->hotel->id, [
                    'phone_number' => $request->string('guest_phone')->toString(),
                    'first_name' => $request->string('guest_first_name')->toString() ?: null,
                    'last_name' => $request->string('guest_last_name')->toString() ?: null,
                    'email' => $request->string('guest_email')->toString() ?: null,
                ]);

                $guests = (array) ($request['guests'] ?? []);

                return ReservationCreator::create([
                    'hotel_id' => $this->hotel->id,
                    'guest_id' => $guest->id,
                    'reservation_id' => $code !== '' ? $code : 'RES-'.strtoupper(Str::random(8)),
                    'arrival_date' => $request->string('arrival_date')->toString(),
                    'departure_date' => $request->string('departure_date')->toString(),
                    'status' => $status,
                    'adults' => $request->integer('adults') ?: 1,
                    'children' => $request->integer('children') ?: 0,
                    'children_ages' => (array) ($request['children_ages'] ?? []),
                    'source' => 'whatsapp',
                    'special_requests' => $request->string('special_requests')->toString() ?: null,
                    'reservation_value' => $request->float('reservation_value', 0),
                    'currency' => $request->string('currency')->toString() ?: null,
                    'guests' => $guests !== [] ? $guests : [['guest_id' => $guest->id, 'is_primary' => true]],
                ], $lines);
            }));
        } catch (ValidationException $e) {
            return collect($e->errors())->flatten()->first();
        }

        DB::afterCommit(fn () => app(CreationNotificationService::class)->whatsAppReservationCreated($reservation));

        return json_encode($reservation->load(['guest', 'reservationGuests.guest', 'reservationRooms.roomType', 'reservationRooms.room'])->toArray());
    }

    /**
     * The model's room request, as ReservationCreator lines: room types by
     * name (active ones only, never created on the fly), room numbers within
     * this hotel. A message string when it cannot be resolved.
     *
     * @return array<int, array<string, mixed>>|string
     */
    private function lines(Request $request): array|string
    {
        $rooms = (array) ($request['rooms'] ?? []);
        $legacyRoomNumber = $request->string('room_number')->toString();

        if ($rooms === [] && $legacyRoomNumber !== '') {
            $rooms = [['room_number' => $legacyRoomNumber]];
        }

        if ($rooms === []) {
            return 'Which room type should I book?';
        }

        $lines = [];

        foreach ($rooms as $item) {
            $quantity = (int) ($item['quantity'] ?? 1);
            $roomNumber = trim((string) ($item['room_number'] ?? ''));
            $typeName = trim((string) ($item['room_type'] ?? ''));
            $room = null;

            if ($roomNumber !== '') {
                // Naming a room is room assignment (spec 020 FR-020), as on
                // POST /reservation.
                if ($this->user && ! $this->user->hasPermission(Permission::RESERVATIONS_ASSIGN_ROOM)) {
                    return 'You do not have permission to choose a specific room. Book the room type, and someone who can assign rooms will place the guest.';
                }

                if ($quantity > 1) {
                    return 'A room number can only be given for a single room, not for a quantity above 1.';
                }

                $room = Room::withoutGlobalScope('hotel')
                    ->where('hotel_id', $this->hotel->id)
                    ->where('room_number', $roomNumber)
                    ->first();

                if (! $room) {
                    return "Room {$roomNumber} does not exist in this hotel.";
                }
            }

            if ($typeName === '' && ! $room) {
                return 'Which room type should I book?';
            }

            $type = $typeName !== '' ? $this->activeType($typeName) : null;

            if ($typeName !== '' && ! $type) {
                return "Unknown room type {$typeName}. Available: ".$this->activeTypeNames().'.';
            }

            $lines[] = [
                'room_type_id' => $type?->id ?? $room->room_type_id,
                'quantity' => $quantity,
                'room_id' => $room?->id,
            ];
        }

        return $lines;
    }

    private function activeType(string $name): ?RoomType
    {
        return RoomType::withoutGlobalScope('hotel')
            ->where('hotel_id', $this->hotel->id)
            ->where('is_active', true)
            ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->first();
    }

    private function activeTypeNames(): string
    {
        return RoomType::withoutGlobalScope('hotel')
            ->where('hotel_id', $this->hotel->id)
            ->where('is_active', true)
            ->orderBy('name')
            ->pluck('name')
            ->implode(', ') ?: 'none';
    }

    /**
     * Get the tool's schema definition.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'guest_phone' => $schema->string()
                ->description("The guest's phone number, used to find or create their guest record, exactly as the admin gave it: do not add or guess a country code. Never a placeholder: ask the admin when they did not give it.")
                ->required(),
            'reservation_code' => $schema->string()
                ->description("The booking platform's reservation code, if the admin gave one (e.g. from a screenshot). One already on file is reported, not booked twice."),
            'guest_first_name' => $schema->string()->description("The guest's first name, if known."),
            'guest_last_name' => $schema->string()->description("The guest's last name, if known."),
            'guest_email' => $schema->string()->description("The guest's email address, if known."),
            'rooms' => $schema->array()
                ->items($schema->object([
                    'room_type' => $schema->string()->description("The room type's name, e.g. Deluxe.")->required(),
                    'quantity' => $schema->integer()->description('How many rooms of this type. Defaults to 1.'),
                    'room_number' => $schema->string()->description('A specific room number, only when quantity is 1.'),
                ]))
                ->description('The rooms to book, by room type and quantity. Ask for the room type if the user did not give one.'),
            'room_number' => $schema->string()->description('Deprecated: a single specific room number. Prefer rooms.'),
            'arrival_date' => $schema->string()->description('Arrival date, YYYY-MM-DD.')->required(),
            'departure_date' => $schema->string()->description('Departure date, YYYY-MM-DD.')->required(),
            'status' => $schema->string()
                ->description('pending or confirmed. Defaults to pending. Guests are checked in with the check-in tool, never here.'),
            'adults' => $schema->integer()->description('Number of adults. Defaults to 1.'),
            'children' => $schema->integer()->description('Number of children. Defaults to 0.'),
            'children_ages' => $schema->array()->items($schema->integer())->description('One age from 0 through 17 for every child.'),
            'guests' => $schema->array()->items($schema->object([
                'guest_id' => $schema->string()->description('Existing guest UUID.'),
                'first_name' => $schema->string(),
                'last_name' => $schema->string(),
                'email' => $schema->string(),
                'phone_number' => $schema->string()->description('Exactly as the admin gave it: do not add or guess a country code.'),
                'is_primary' => $schema->boolean(),
            ]))->description('All reservation guests. Exactly one entry must be primary.'),
            'special_requests' => $schema->string()->description('Any special requests the guest mentioned.'),
            'reservation_value' => $schema->number()->description('The total value of the reservation, if known.'),
            'currency' => $schema->string()->description("One of the hotel's currencies, a 3-letter code (see the hotel settings). Defaults to the hotel's main currency."),
        ];
    }
}
