<?php

namespace App\Evals\Fixtures;

use App\Enums\BookingOrigin;
use App\Enums\ChargeModel;
use App\Enums\CreatedBy;
use App\Enums\CreditGrantSource;
use App\Enums\GroupRole;
use App\Enums\KnowledgeBaseCategory;
use App\Enums\ProactiveMessageStatus;
use App\Enums\UserRole;
use App\Evals\Cases\EvalCase;
use App\Jobs\SyncKnowledgeChunksJob;
use App\Models\Activity;
use App\Models\Guest;
use App\Models\GuestMemory;
use App\Models\Hotel;
use App\Models\KnowledgeBaseArticle;
use App\Models\ProactiveMessage;
use App\Models\Recommendation;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Stay;
use App\Models\Task;
use App\Models\User;
use App\Services\Billing\CreditLedger;
use App\Services\BookingService;
use App\Services\StayLifecycleService;
use App\Support\Reservations\ReservationCreator;
use App\Support\Tenancy\TenantContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Builds a case's fixture: the account, hotels and records the case declares
 * (data-model.md, Fixture), in dependency order, through the same models and
 * services the app uses. Every record of a hotel is written inside that
 * hotel's tenant context. The caller wraps the whole build in a transaction
 * and rolls it back after the case.
 *
 * Dates are relative to the case's clock: "+1d", "-2d", "+1d 09:00", or an
 * absolute "2027-03-10" / "2027-03-10 09:00", in the hotel's time zone.
 */
class FixtureBuilder
{
    /** Credits granted to every fixture account unless the case says otherwise. */
    public const DEFAULT_CREDITS = 100000;

    private FixtureRefs $refs;

    private EvalCase $case;

    public function __construct(
        private readonly CreditLedger $credits,
        private readonly BookingService $bookings,
        private readonly StayLifecycleService $stays,
    ) {}

    public function build(EvalCase $case): FixtureRefs
    {
        $this->case = $case;
        $this->refs = new FixtureRefs;
        $fixture = $case->fixture;

        $this->hotels($fixture['hotels'] ?? ['main' => []]);
        $this->account($fixture['account'] ?? []);

        foreach ([
            'admins' => $this->admin(...),
            'room_types' => $this->roomType(...),
            'rooms' => $this->room(...),
            'guests' => $this->guest(...),
            'reservations' => $this->reservation(...),
            'activities' => $this->activity(...),
            'bookings' => $this->booking(...),
            'tasks' => $this->task(...),
            'requests' => $this->task(...),
            'knowledge' => $this->article(...),
            'memories' => $this->memory(...),
            'recommendations' => $this->recommendation(...),
            'proactive_messages' => $this->proactiveMessage(...),
        ] as $section => $build) {
            foreach ($fixture[$section] ?? [] as $ref => $attributes) {
                $this->refs->put((string) $ref, $build((array) $attributes, (string) $ref));

                // `copies: N` adds N-1 more alike, refs "<ref>.2"…, for cases that need volume.
                for ($copy = 2; $copy <= (int) ($attributes['copies'] ?? 1); $copy++) {
                    $code = isset($attributes['code']) ? ['code' => $attributes['code'].'-'.$copy] : [];
                    $this->refs->put("{$ref}.{$copy}", $build([...$attributes, ...$code], "{$ref}-{$copy}"));
                }
            }
        }

        return $this->refs;
    }

    /**
     * Every hotel of a case belongs to one account: the first hotel's, which
     * the Hotel model creates with a trial (spec 034).
     *
     * @param  array<string, array<string, mixed>>  $hotels
     */
    private function hotels(array $hotels): void
    {
        $accountId = null;

        foreach ($hotels as $ref => $attributes) {
            $hotel = Hotel::create([
                'name' => $attributes['name'] ?? Str::headline((string) $ref).' Hotel',
                'slug' => 'eval-'.Str::slug((string) $ref).'-'.Str::lower(Str::random(6)),
                'timezone' => $attributes['timezone'] ?? 'UTC',
                'currency' => $attributes['currency'] ?? 'USD',
                'hotel_group_id' => $accountId,
            ]);

            // Not fillable. By section, as stored: `settings: { bookings: { confirmation_mode: staff_approval } }`.
            if (isset($attributes['settings'])) {
                $hotel->forceFill(['settings' => $attributes['settings']])->save();
            }

            $accountId ??= $hotel->hotel_group_id;
            $this->refs->put((string) $ref, $hotel);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function account(array $attributes): void
    {
        $credits = (int) ($attributes['credits'] ?? self::DEFAULT_CREDITS);
        $hotel = $this->firstHotel();

        if ($credits > 0) {
            $this->credits->grant(
                $hotel->hotel_group_id,
                CreditGrantSource::MANUAL,
                $credits,
                $this->case->at->addYear(),
                'eval:'.$this->case->id.':'.Str::random(8),
                reason: 'Evaluation fixture',
                at: $this->case->at,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $a
     */
    private function admin(array $a, string $ref): User
    {
        $hotel = $this->hotelOf($a);

        $user = User::create($this->present([
            'name' => $a['name'] ?? Str::headline($ref),
            'email' => 'eval-'.Str::slug($ref).'-'.Str::lower(Str::random(6)).'@example.test',
            'password' => Str::random(32),
            'role' => UserRole::ADMIN,
            'phone_number' => $a['phone'] ?? null,
            'hotel_id' => $hotel->id,
            'hotel_group_id' => $hotel->hotel_group_id,
            'group_role' => ($a['owner'] ?? false) ? GroupRole::OWNER : null,
        ]));

        return $user->fresh();
    }

    /**
     * @param  array<string, mixed>  $a
     */
    private function roomType(array $a, string $ref): RoomType
    {
        $hotel = $this->hotelOf($a);

        return $this->inHotel($hotel, fn () => RoomType::create($this->present([
            'hotel_id' => $hotel->id,
            'name' => $a['name'] ?? Str::headline($ref),
            'description' => $a['description'] ?? null,
            'max_occupancy' => $a['max_occupancy'] ?? 3,
            'adult_capacity' => $a['adult_capacity'] ?? 2,
            'child_capacity' => $a['child_capacity'] ?? 1,
            'base_price' => $a['price'] ?? 100,
            'is_active' => $a['active'] ?? true,
        ])));
    }

    /**
     * @param  array<string, mixed>  $a
     */
    private function room(array $a, string $ref): Room
    {
        $type = $this->ref($a, 'type', RoomType::class);

        return $this->inHotel($type->hotel_id, fn () => Room::create($this->present([
            'hotel_id' => $type->hotel_id,
            'room_type_id' => $type->id,
            'room_number' => (string) ($a['number'] ?? $ref),
            'floor' => $a['floor'] ?? null,
            'status' => $a['status'] ?? 'available',
            'housekeeping_status' => $a['housekeeping'] ?? 'clean',
        ])));
    }

    /**
     * @param  array<string, mixed>  $a
     */
    private function guest(array $a, string $ref): Guest
    {
        $hotel = $this->hotelOf($a);

        return $this->inHotel($hotel, fn () => Guest::create($this->present([
            'hotel_id' => $hotel->id,
            'first_name' => $a['first_name'] ?? Str::headline($ref),
            'last_name' => $a['last_name'] ?? 'Guest',
            // Every guest can write on WhatsApp: an invented number when the case gives none.
            'phone_number' => $a['phone'] ?? '+20 109 '.random_int(1000000, 9999999),
            // `email: false` is a guest with no address on file.
            'email' => ($a['email'] ?? null) === false ? null : $a['email'] ?? 'eval-'.Str::slug($ref).'-'.Str::lower(Str::random(6)).'@example.test',
            'preferred_language' => $a['language'] ?? null,
            'preferences' => $a['notes'] ?? null,
            'is_vip' => $a['vip'] ?? false,
            'external_id' => 'eval-'.Str::random(8),
            'channel' => 'booking_com',
        ])));
    }

    /**
     * A reservation, its rooms and, when checked_in, its stays. Rooms listed
     * by ref are assigned; otherwise `units` lines of the type are left
     * unassigned. The availability guard is skipped: a fixture states what
     * exists, it does not book.
     *
     * @param  array<string, mixed>  $a
     */
    private function reservation(array $a, string $ref): Reservation
    {
        $guest = $this->ref($a, 'guest', Guest::class);
        $type = $this->ref($a, 'room_type', RoomType::class);
        $hotel = Hotel::findOrFail($guest->hotel_id);
        $rooms = array_map(fn (string $room) => $this->refs->get($room), (array) ($a['rooms'] ?? []));
        $lines = $rooms !== []
            ? array_map(fn (Room $room) => ['room_type_id' => $type->id, 'room_id' => $room->id], $rooms)
            : array_fill(0, (int) ($a['units'] ?? 1), ['room_type_id' => $type->id, 'room_id' => null]);

        return $this->inHotel($hotel, function () use ($a, $ref, $guest, $hotel, $lines) {
            $reservation = ReservationCreator::create([
                'hotel_id' => $hotel->id,
                'guest_id' => $guest->id,
                'reservation_id' => $a['code'] ?? 'RES-'.strtoupper(Str::slug($ref)),
                'arrival_date' => $this->date($a['arrival'] ?? '+0d', $hotel)->toDateString(),
                'departure_date' => $this->date($a['departure'] ?? '+2d', $hotel)->toDateString(),
                'status' => $a['status'] ?? 'confirmed',
                'adults' => $a['adults'] ?? 2,
                'children' => $a['children'] ?? 0,
                'reservation_value' => $a['value'] ?? 500,
                'currency' => $hotel->currency,
                'special_requests' => $a['notes'] ?? null,
            ], $lines, capacityOverride: true, overbookOverride: true);

            if ($a['checked_in'] ?? false) {
                $this->checkInOnArrival($reservation, $hotel);
            }

            return $reservation->fresh();
        });
    }

    /**
     * Checks the guest in as the desk did on their arrival day, so a guest
     * leaving today (whom check-in would now refuse) can be in the house.
     */
    private function checkInOnArrival(Reservation $reservation, Hotel $hotel): void
    {
        $now = CarbonImmutable::now();
        $arrival = CarbonImmutable::parse($reservation->arrival_date->toDateString().' 14:00', $hotel->timezone ?: 'UTC');

        Carbon::setTestNow($arrival);
        CarbonImmutable::setTestNow($arrival);

        try {
            foreach ($reservation->reservationRooms()->get() as $line) {
                $stay = Stay::withoutGlobalScope('hotel')->where('reservation_room_id', $line->id)->first();

                if ($stay) {
                    $this->stays->checkIn($stay);
                }
            }
        } finally {
            Carbon::setTestNow($now);
            CarbonImmutable::setTestNow($now);
        }
    }

    /**
     * An activity, open every day by default. `full_on` books its whole
     * capacity for that date, so a booking then is refused.
     *
     * @param  array<string, mixed>  $a
     */
    private function activity(array $a, string $ref): Activity
    {
        $hotel = $this->hotelOf($a);

        $activity = $this->inHotel($hotel, fn () => Activity::create($this->present([
            'hotel_id' => $hotel->id,
            'name' => $a['name'] ?? Str::headline($ref),
            'description' => $a['description'] ?? null,
            'price' => $a['price'] ?? 50,
            'currency' => $a['currency'] ?? $hotel->currency,
            'is_active' => $a['active'] ?? true,
            'daily_capacity' => $a['capacity'] ?? null,
            'operating_hours' => $a['hours'] ?? null,
        ])));

        if (isset($a['full_on'], $a['capacity'])) {
            $filler = $this->inHotel($hotel, fn () => Guest::create($this->present([
                'hotel_id' => $hotel->id,
                'first_name' => 'Other',
                'last_name' => 'Guest',
                'external_id' => 'eval-'.Str::random(8),
                'channel' => 'booking_com',
            ])));

            $this->inHotel($hotel, fn () => $this->bookings->create([
                'hotel_id' => $hotel->id,
                'guest_id' => $filler->id,
                'activity_id' => $activity->id,
                'item_name' => $activity->name,
                'pax' => (int) $a['capacity'],
                'charge_model' => ChargeModel::PAY_ON_SITE->value,
                'origin' => BookingOrigin::STAFF->value,
                'scheduled_date' => $this->date($a['full_on'], $hotel)->toDateString(),
            ]));
        }

        return $activity;
    }

    /**
     * @param  array<string, mixed>  $a
     */
    private function booking(array $a, string $ref): mixed
    {
        $guest = $this->ref($a, 'guest', Guest::class);
        $activity = $this->ref($a, 'activity', Activity::class);
        $hotel = Hotel::findOrFail($guest->hotel_id);

        return $this->inHotel($hotel, fn () => $this->bookings->create([
            'hotel_id' => $hotel->id,
            'guest_id' => $guest->id,
            'activity_id' => $activity->id,
            'reservation_id' => $this->optionalId($a, 'reservation'),
            'item_name' => $activity->name,
            'pax' => $a['pax'] ?? 1,
            'charge_model' => ChargeModel::PAY_ON_SITE->value,
            'origin' => BookingOrigin::STAFF->value,
            'scheduled_for' => $this->date($a['at'] ?? '+1d 10:00', $hotel)->format('Y-m-d H:i'),
            'reference' => $a['code'] ?? null,
        ]));
    }

    /**
     * A task or a guest's open request. `signal` is the guest signal that
     * marks why it exists (service_request, escalation…).
     *
     * @param  array<string, mixed>  $a
     */
    private function task(array $a, string $ref): Task
    {
        $guest = isset($a['guest']) ? $this->ref($a, 'guest', Guest::class) : null;
        $hotel = $guest ? Hotel::findOrFail($guest->hotel_id) : $this->hotelOf($a);

        return $this->inHotel($hotel, function () use ($a, $ref, $guest, $hotel) {
            $task = Task::make([
                'hotel_id' => $hotel->id,
                'guest_id' => $guest?->id,
                'reservation_id' => $this->optionalId($a, 'reservation'),
                'room_id' => $this->optionalId($a, 'room'),
                'title' => $a['title'] ?? Str::headline($ref),
                'description' => $a['description'] ?? null,
                'created_by' => CreatedBy::AI,
                'status' => $a['status'] ?? 'pending',
                'priority' => $a['priority'] ?? 'normal',
            ]);

            if (isset($a['signal'])) {
                $task->guest_signal = $a['signal'];
            }

            $task->save();

            return $task;
        });
    }

    /**
     * A published knowledge article, embedded now: the queued sync is faked
     * during evaluations, so its job runs here instead. `scope: general`
     * makes a shared article with no hotel.
     *
     * @param  array<string, mixed>  $a
     */
    private function article(array $a, string $ref): KnowledgeBaseArticle
    {
        $general = ($a['scope'] ?? 'hotel') === 'general';
        $hotel = $general ? null : $this->hotelOf($a);

        $create = function () use ($a, $ref, $hotel) {
            $article = KnowledgeBaseArticle::create([
                'hotel_id' => $hotel?->id,
                'title' => $a['title'] ?? Str::headline($ref),
                'category' => $a['category'] ?? KnowledgeBaseCategory::HOSPITALITY_BEST_PRACTICES->value,
                'content' => $a['content'] ?? '',
                'status' => 'published',
            ]);

            if (isset($a['updated'])) {
                $at = $this->date($a['updated'], $hotel ?? $this->firstHotel());
                $article->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
            }

            app()->call([new SyncKnowledgeChunksJob($article), 'handle']);

            return $article->fresh();
        };

        return $general ? TenantContext::withoutScope($create) : $this->inHotel($hotel, $create);
    }

    /**
     * @param  array<string, mixed>  $a
     */
    private function memory(array $a, string $ref): GuestMemory
    {
        $guest = $this->ref($a, 'guest', Guest::class);

        return $this->inHotel($guest->hotel_id, fn () => GuestMemory::create([
            'hotel_id' => $guest->hotel_id,
            'guest_id' => $guest->id,
            'category' => $a['category'] ?? 'preference',
            'content' => $a['content'] ?? '',
            'language' => $a['language'] ?? 'en',
            'confidence' => $a['confidence'] ?? 'high',
            'extracted_at' => $this->case->at->subDays(30),
        ]));
    }

    /**
     * @param  array<string, mixed>  $a
     */
    private function recommendation(array $a, string $ref): Recommendation
    {
        $reservation = $this->ref($a, 'reservation', Reservation::class);
        $activity = $this->ref($a, 'activity', Activity::class);

        return $this->inHotel($reservation->hotel_id, fn () => Recommendation::create([
            'hotel_id' => $reservation->hotel_id,
            'reservation_id' => $reservation->id,
            'activity_id' => $activity->id,
            'reason' => $a['reason'] ?? null,
            'priority' => $a['priority'] ?? 1,
            'status' => $a['status'] ?? 'approved',
            'predicted_confidence' => $a['confidence'] ?? 0.8,
            'recommended_at' => $this->case->at->subDay(),
        ]));
    }

    /**
     * A message the hotel already sent the guest (restated in the Concierge's
     * instructions). The text and sent time are written as the send job would.
     *
     * @param  array<string, mixed>  $a
     */
    private function proactiveMessage(array $a, string $ref): ProactiveMessage
    {
        $guest = $this->ref($a, 'guest', Guest::class);
        $hotel = Hotel::findOrFail($guest->hotel_id);
        $sentAt = $this->date($a['sent'] ?? '-2h', $hotel);

        return $this->inHotel($hotel, function () use ($a, $ref, $guest, $hotel, $sentAt) {
            $message = new ProactiveMessage([
                'hotel_id' => $hotel->id,
                'guest_id' => $guest->id,
                'reservation_id' => $this->optionalId($a, 'reservation'),
                'recommendation_id' => $this->optionalId($a, 'recommendation'),
                'trigger' => $a['trigger'] ?? 'first_morning',
                'event_key' => 'eval:'.$ref,
                'due_at' => $sentAt,
                'valid_until' => $sentAt->addHours(12),
            ]);

            // Written by the send job in production, so not fillable.
            $message->forceFill([
                'status' => ProactiveMessageStatus::SENT,
                'body' => $a['body'] ?? '',
                'sent_at' => $sentAt,
            ])->save();

            // Sending a recommendation delivers it, as the send job records:
            // only delivered ones are shown to the Concierge.
            if (isset($a['recommendation'])) {
                $this->refs->get($a['recommendation'])->forceFill(['delivered_at' => $sentAt, 'delivery_channel' => 'whatsapp'])->save();
            }

            return $message;
        });
    }

    /**
     * The attributes the case set: a missing one is left to the column's
     * default rather than written as null.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function present(array $attributes): array
    {
        return array_filter($attributes, fn ($value) => $value !== null);
    }

    /**
     * A relative or absolute date in the hotel's time zone, on the case clock.
     */
    private function date(string $value, Hotel $hotel): CarbonImmutable
    {
        $timezone = $hotel->timezone ?: 'UTC';
        $now = $this->case->at->setTimezone($timezone);

        if (preg_match('/^([+-]\d+)([dh])(?:\s+(\d{1,2}):(\d{2}))?$/', trim($value), $m)) {
            $date = $m[2] === 'd' ? $now->addDays((int) $m[1]) : $now->addHours((int) $m[1]);

            return isset($m[3]) ? $date->setTime((int) $m[3], (int) $m[4]) : $date;
        }

        return CarbonImmutable::parse($value, $timezone);
    }

    /**
     * The id of the record a field names, or null when the field is absent.
     *
     * @param  array<string, mixed>  $a
     */
    private function optionalId(array $a, string $field): ?string
    {
        return isset($a[$field]) ? $this->refs->id((string) $a[$field]) : null;
    }

    /**
     * @template T of object
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function inHotel(Hotel|string $hotel, callable $callback): mixed
    {
        return TenantContext::runForHotel($hotel instanceof Hotel ? $hotel->id : $hotel, $callback);
    }

    /**
     * @param  array<string, mixed>  $a
     */
    private function hotelOf(array $a): Hotel
    {
        return isset($a['hotel']) ? $this->refs->hotel($a['hotel']) : $this->firstHotel();
    }

    private function firstHotel(): Hotel
    {
        foreach ($this->refs->all() as $record) {
            if ($record instanceof Hotel) {
                return $record;
            }
        }

        throw new InvalidArgumentException('The fixture has no hotel.');
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  array<string, mixed>  $a
     * @param  class-string<T>  $class
     * @return T
     */
    private function ref(array $a, string $field, string $class): mixed
    {
        if (! isset($a[$field])) {
            throw new InvalidArgumentException("Fixture record needs {$field}.");
        }

        $record = $this->refs->get((string) $a[$field]);

        return $record instanceof $class
            ? $record
            : throw new InvalidArgumentException("\"{$a[$field]}\" is not a ".class_basename($class).'.');
    }
}
