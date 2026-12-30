<?php

use App\Ai\Agents\AdminAdvisorAgent;
use App\Ai\Agents\DocumentVisionAgent;
use App\Ai\Agents\TurnSignalAgent;
use App\Ai\Tools\Admin\AdminToolset;
use App\Ai\Tools\Admin\GuardedTool;
use App\Ai\Tools\AuditedTool;
use App\Ai\Tools\KnowledgeSearchTool;
use App\Ai\Tools\PitchActivityTool;
use App\Ai\Tools\UpdateRecommendationTool;
use App\Enums\AttributionMethod;
use App\Enums\BookingOrigin;
use App\Enums\ChargeModel;
use App\Enums\ConversationChannel;
use App\Enums\GatewayEventType;
use App\Enums\GroupRole;
use App\Enums\ImportStatus;
use App\Enums\KnowledgeAudience;
use App\Enums\MeterFeature;
use App\Enums\OrderKind;
use App\Enums\OutcomeType;
use App\Enums\PaymentMethodKind;
use App\Enums\Permission;
use App\Enums\SubscriptionState;
use App\Enums\UserRole;
use App\Jobs\Billing\EnforceBillingStandingJob;
use App\Jobs\EvaluateProactiveTriggersJob;
use App\Jobs\PrepareReservationImportJob;
use App\Jobs\WriteReservationImportJob;
use App\Models\Activity;
use App\Models\ActivityCategory;
use App\Models\AdvisorConversation;
use App\Models\AiInsights;
use App\Models\Booking;
use App\Models\BookingUpdate;
use App\Models\Concerns\RecordsEvents;
use App\Models\CreditRateSet;
use App\Models\EventLog;
use App\Models\Guest;
use App\Models\GuestMemory;
use App\Models\GuestMemoryExtraction;
use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Models\HotelPolicy;
use App\Models\HousekeepingDayRun;
use App\Models\ImportMatch;
use App\Models\ImportUpload;
use App\Models\KnowledgeBaseArticle;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeDocument;
use App\Models\MeterEvent;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\PitchDecision;
use App\Models\PlanVersion;
use App\Models\ProactiveMessage;
use App\Models\Recommendation;
use App\Models\RecommendationOutcome;
use App\Models\Reservation;
use App\Models\ReservationGuest;
use App\Models\ReservationImport;
use App\Models\ReservationImportDraft;
use App\Models\ReservationImportMapping;
use App\Models\ReservationImportPreview;
use App\Models\ReservationImportRow;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Sale;
use App\Models\StaffRole;
use App\Models\Stay;
use App\Models\Subscription;
use App\Models\Task;
use App\Models\TaskCategory;
use App\Models\Team;
use App\Models\User;
use App\Models\WhatsAppDevice;
use App\Models\WhatsAppInboundMessage;
use App\Services\Billing\BillingStanding;
use App\Services\Billing\CreditBalances;
use App\Services\Billing\CreditLedger;
use App\Services\Billing\Gateway\Drivers\FakeGateway;
use App\Services\Billing\Gateway\Drivers\KashierGateway;
use App\Services\Billing\Gateway\PaymentDetails;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\SubscriptionPayments;
use App\Services\Billing\Subscriptions;
use App\Services\BookingService;
use App\Services\Metering\MeteringService;
use App\Services\Pitching\PitchCoordinator;
use App\Services\RecommendationOutcomeService;
use App\Services\StayLifecycleService;
use App\Services\WhatsAppMessageService;
use App\Support\Audit\EventLogger;
use App\Support\Billing\Money;
use App\Support\Knowledge\ChunkSynchronizer;
use App\Support\Knowledge\Extraction\Segment;
use App\Support\PhoneNumber;
use App\Support\Pitching\PitchTurn;
use App\Support\Proactive\ProactiveSettings;
use App\Support\Reservations\ReservationCreator;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Jkudish\LaravelAiPricing\Contracts\CostResolver;
use Jkudish\LaravelAiPricing\Facades\AiPricing;
use Jkudish\LaravelAiPricing\ResponseCostResolver;
use Jkudish\LaravelAiPricing\Sources\ConfiguredPricingSource;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\Request;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Cached Config Guard
|--------------------------------------------------------------------------
|
| A cached config makes Laravel ignore phpunit.xml, so RefreshDatabase would
| run against the database named in the cache (the dev database). Refuse to
| run instead, before any test file loads or any database is touched. The
| cache file is left alone on purpose.
|
*/

if (file_exists(dirname(__DIR__).'/bootstrap/cache/config.php')) {
    fwrite(STDERR, PHP_EOL
        .'Refusing to run tests: the configuration is cached (bootstrap/cache/config.php).'.PHP_EOL
        .'Tests would use the cached (dev) database settings instead of phpunit.xml.'.PHP_EOL
        .'Run `php artisan config:clear` and try again.'.PHP_EOL.PHP_EOL);

    exit(1);
}

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
 // ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/*
| WP-5 (close the loop) fixtures. They live here rather than in one of the
| three test files that need them so no file depends on another having been
| loaded first.
*/

/**
 * A pairing code as connect() issues it: named for pairing and expiring. The
 * device and webhook tests both redeem one.
 */
function pairingCodeFor(User $user, ?CarbonInterface $expiresAt = null): string
{
    return $user->createToken(
        WhatsAppDevice::PAIRING_TOKEN_NAME,
        expiresAt: $expiresAt ?? now()->addMinutes(15),
    )->plainTextToken;
}

function wp5Headers(): array
{
    return ['X-API-KEY' => 'test-api-key'];
}

function wp5AdminWithHotel(): array
{
    $admin = User::factory()->role(UserRole::ADMIN)->create();
    $hotel = Hotel::create([
        'name' => 'Close The Loop Hotel',
        'slug' => 'close-the-loop-'.uniqid(),
        'currency' => 'USD',
    ]);
    $admin->update(['hotel_id' => $hotel->id]);

    return [$admin->fresh(), $hotel];
}

/**
 * A recommendation with everything the matcher and the report need: a guest,
 * a reservation, and an activity, all in one hotel.
 *
 * @return array{0: Recommendation, 1: Guest, 2: Activity}
 */
function wp5Recommendation(Hotel $hotel, array $overrides = []): array
{
    $guest = Guest::create([
        'hotel_id' => $hotel->id,
        'external_id' => 'ext-'.uniqid(),
        'channel' => 'booking_com',
    ]);

    $reservation = Reservation::create([
        'hotel_id' => $hotel->id,
        'guest_id' => $guest->id,
        'reservation_id' => 'RES-'.Str::random(8),
        'arrival_date' => '2026-09-01',
        'departure_date' => '2026-09-06',
        'status' => 'confirmed',
    ]);

    $activity = Activity::create([
        'hotel_id' => $hotel->id,
        'name' => 'Sunset dive '.uniqid(),
        'price' => 60,
        'currency' => 'USD',
    ]);

    $recommendation = Recommendation::create(array_merge([
        'hotel_id' => $hotel->id,
        'reservation_id' => $reservation->id,
        'activity_id' => $activity->id,
        // Approved: these fixtures stand for recommendations a guest may be offered.
        'status' => 'approved',
        'recommended_at' => now()->subHours(9),
    ], $overrides));

    return [$recommendation, $guest, $activity];
}

function wp5Booking(Hotel $hotel, array $overrides = []): Booking
{
    return app(BookingService::class)->create(array_merge([
        'hotel_id' => $hotel->id,
        'scheduled_date' => now()->toDateString(),
        'item_name' => 'Sunset dive',
        'charge_model' => ChargeModel::PAY_ON_SITE->value,
        'origin' => BookingOrigin::GUEST_REQUEST->value,
        'expected_value' => 60,
        'currency' => 'USD',
    ], $overrides));
}

/**
 * A sale as SaleService would save it (spec 049). `voided` marks it voided.
 */
function makeSale(Hotel $hotel, array $overrides = []): Sale
{
    $voided = $overrides['voided'] ?? false;
    unset($overrides['voided']);

    $sale = Sale::create([
        'hotel_id' => $hotel->id,
        'item' => 'Sunset dive',
        'category' => 'activities',
        'amount' => 60,
        'currency' => 'USD',
        'sold_at' => now(),
        'source' => 'manual',
        // A reservation is only ever paid under Rooms (spec 051).
        ...(isset($overrides['reservation_id']) ? [
            'category' => 'rooms',
            'source' => 'reservation',
            'covered_amount' => $overrides['amount'] ?? 60,
            'covered_currency' => $overrides['currency'] ?? 'USD',
        ] : []),
        ...$overrides,
    ]);

    if ($voided) {
        $sale->forceFill(['voided_at' => now(), 'void_reason' => 'Entered twice'])->save();
    }

    return $sale;
}

function wp5Outcome(Recommendation $recommendation): ?RecommendationOutcome
{
    return RecommendationOutcome::withoutGlobalScope('hotel')
        ->where('recommendation_id', $recommendation->id)
        ->first();
}

/*
 * Shared by the reservation tests (controller, import, room occupancy). Kept
 * here, not in one of those files, so each file runs on its own and in
 * parallel.
 */
function apiHeaders(): array
{
    return ['X-API-KEY' => 'test-api-key'];
}

function adminWithHotel(): array
{
    $admin = User::factory()->role(UserRole::ADMIN)->create();
    $hotel = Hotel::create([
        'name' => 'Grand Harbor Hotel',
        'slug' => 'grand-harbor-hotel-'.$admin->id,
        'currency' => 'USD',
    ]);
    $admin->update(['hotel_id' => $hotel->id]);

    return [$admin->fresh(), $hotel];
}

function reservationFor(Hotel $hotel, array $overrides = []): Reservation
{
    $guest = Guest::create([
        'hotel_id' => $hotel->id,
        'external_id' => 'ext-'.$hotel->id,
        'channel' => 'booking_com',
    ]);

    return Reservation::create(array_merge([
        'hotel_id' => $hotel->id,
        'guest_id' => $guest->id,
        'reservation_id' => 'RES-'.strtoupper(Str::random(8)),
        'arrival_date' => '2026-09-01',
        'departure_date' => '2026-09-04',
    ], $overrides));
}

/**
 * Rooms require a room type. Tests that do not care which one file the room
 * under the hotel's default type, created on first use.
 */
function roomTypeIdFor(Hotel $hotel): string
{
    return RoomType::resolveFor($hotel->id)->id;
}

/**
 * A reservation with the given lines, written straight to the models (the
 * fixture path; it skips ReservationCreator's validation and occupancy sync).
 * Each line is ['room_type_id' => …, 'room_id' => ?, 'status' => ?]; a line
 * with a room but no type is filed under that room's type.
 *
 * @param  array<int, array<string, mixed>>  $lines
 * @param  array<string, mixed>  $attributes
 */
function createReservationWithRooms(Hotel $hotel, array $lines, array $attributes = []): Reservation
{
    $reservation = Reservation::create([
        'hotel_id' => $hotel->id,
        'guest_id' => $attributes['guest_id'] ?? Guest::create([
            'hotel_id' => $hotel->id,
            'external_id' => 'ext-'.Str::random(8),
            'channel' => 'booking_com',
        ])->id,
        'reservation_id' => 'RES-'.Str::random(8),
        'arrival_date' => now()->toDateString(),
        'departure_date' => now()->addDays(2)->toDateString(),
        'status' => 'confirmed',
        'adults' => 1,
        'children' => 0,
        ...$attributes,
    ]);

    foreach ($lines as $line) {
        $roomTypeId = $line['room_type_id']
            ?? (isset($line['room_id']) ? Room::withoutGlobalScope('hotel')->findOrFail($line['room_id'])->room_type_id : roomTypeIdFor($hotel));

        ReservationRoom::create([
            'hotel_id' => $hotel->id,
            'reservation_id' => $reservation->id,
            'room_type_id' => $roomTypeId,
            'room_id' => $line['room_id'] ?? null,
            'status' => $line['status'] ?? 'reserved',
        ]);
    }

    return $reservation;
}

/*
| Availability fixtures (SPEC-020), shared by the service, controller, guard,
| concurrency and AI tool tests.
*/

/**
 * A hotel whose owner is its admin (`adminOfHotel($hotel)`).
 */
function avHotel(string $timezone = 'UTC'): Hotel
{
    $admin = User::factory()->role(UserRole::ADMIN)->create();
    $hotel = Hotel::create([
        'name' => 'Availability Hotel',
        'slug' => 'availability-hotel-'.$admin->id,
        'currency' => 'USD',
        'timezone' => $timezone,
        // Phone numbers need a country to be completed with (spec 047).
        'country_code' => 'EG',
    ]);
    $admin->update(['hotel_id' => $hotel->id]);

    return $hotel;
}

function avType(Hotel $hotel, string $name, bool $active = true): RoomType
{
    return RoomType::create([
        'hotel_id' => $hotel->id,
        'name' => $name,
        'max_occupancy' => 3,
        'adult_capacity' => 2,
        'child_capacity' => 1,
        'base_price' => 100,
        'is_active' => $active,
    ]);
}

/**
 * @return list<Room>
 */
function avRooms(Hotel $hotel, RoomType $type, int $count, ?string $status = null): array
{
    $rooms = [];

    for ($i = 0; $i < $count; $i++) {
        $rooms[] = Room::create([
            'hotel_id' => $hotel->id,
            'room_type_id' => $type->id,
            'room_number' => $type->name.'-'.uniqid(),
            'status' => $status ?? 'available',
        ]);
    }

    return $rooms;
}

/**
 * A reservation holding `$units` lines of one type, written straight to the
 * models (no availability guard).
 */
function avBook(Hotel $hotel, RoomType $type, string $arrival, string $departure, string $status = 'confirmed', int $units = 1, string $lineStatus = 'reserved'): Reservation
{
    return createReservationWithRooms(
        $hotel,
        array_fill(0, $units, ['room_type_id' => $type->id, 'status' => $lineStatus]),
        ['arrival_date' => $arrival, 'departure_date' => $departure, 'status' => $status],
    );
}

/**
 * The hotel's default room type with at least `$stock` rooms in it, for tests
 * that book through ReservationCreator and do not care about availability:
 * the guard (SPEC-020) rejects a booking of a type with no free room. Stock
 * rooms are numbered "STOCK-{n}" so they never collide with rooms a test names.
 */
function bookableTypeIdFor(Hotel $hotel, int $stock = 5): string
{
    $typeId = roomTypeIdFor($hotel);
    $have = Room::withoutGlobalScope('hotel')
        ->where('hotel_id', $hotel->id)
        ->where('room_type_id', $typeId)
        ->where('room_number', 'like', 'STOCK-%')
        ->count();

    for ($i = $have + 1; $i <= $stock; $i++) {
        Room::create(['hotel_id' => $hotel->id, 'room_type_id' => $typeId, 'room_number' => "STOCK-{$i}"]);
    }

    return $typeId;
}

/*
| Front-desk fixtures (SPEC-023/024/025), shared by the check-in, check-out,
| list, deprecation, AI tool and task tests.
*/

/**
 * A hotel (its owner is the admin) with a Deluxe type and `$rooms` rooms.
 *
 * @return array{0: Hotel, 1: RoomType, 2: list<Room>}
 */
function fdHotel(int $rooms = 3, string $timezone = 'UTC'): array
{
    $hotel = avHotel($timezone);
    $type = avType($hotel, 'Deluxe');

    return [$hotel, $type, avRooms($hotel, $type, $rooms)];
}

/**
 * A reservation booked through ReservationCreator, arriving today (hotel
 * time) for two nights, one line per entry of `$roomIds` (null: unassigned).
 *
 * @param  list<?string>  $roomIds
 * @param  array<string, mixed>  $attributes
 */
function fdBook(Hotel $hotel, RoomType $type, array $roomIds, array $attributes = []): Reservation
{
    $today = now($hotel->timezone)->toDateString();

    return ReservationCreator::create([
        'hotel_id' => $hotel->id,
        'guest_id' => Guest::create(['hotel_id' => $hotel->id, 'external_id' => 'ext-'.Str::random(8), 'channel' => 'booking_com', 'first_name' => 'Guest', 'last_name' => Str::random(5)])->id,
        'reservation_id' => 'RES-'.strtoupper(Str::random(8)),
        'arrival_date' => $today,
        'departure_date' => now($hotel->timezone)->addDays(2)->toDateString(),
        'status' => 'confirmed',
        'adults' => 1,
        'children' => 0,
        'reservation_value' => 200,
        ...$attributes,
    ], array_map(fn (?string $roomId) => ['room_type_id' => $type->id, 'room_id' => $roomId], $roomIds));
}

/**
 * The reservation's stays in line order.
 *
 * @return list<Stay>
 */
function fdStays(Reservation $reservation): array
{
    return $reservation->reservationRooms()->get()
        ->map(fn (ReservationRoom $line) => Stay::withoutGlobalScope('hotel')->where('reservation_room_id', $line->id)->first())
        ->filter()
        ->values()
        ->all();
}

/**
 * @param  list<Permission>  $permissions
 */
function fdEmployee(Hotel $hotel, array $permissions): User
{
    $role = StaffRole::create([
        'hotel_id' => $hotel->id,
        'name' => 'Role '.uniqid(),
        'permissions' => array_map(fn (Permission $permission) => $permission->value, $permissions),
    ]);

    return User::factory()->role(UserRole::EMPLOYEE)->create(['hotel_id' => $hotel->id, 'staff_role_id' => $role->id]);
}

function fdPost($test, User $user, string $uri, array $payload = []): TestResponse
{
    return $test->withHeaders(['X-API-KEY' => 'test-api-key'])->actingAs($user, 'sanctum')->postJson($uri, $payload);
}

function fdGet($test, User $user, string $uri): TestResponse
{
    return $test->withHeaders(['X-API-KEY' => 'test-api-key'])->actingAs($user, 'sanctum')->getJson($uri);
}

/*
|--------------------------------------------------------------------------
| Housekeeping and maintenance fixtures (SPEC-030/033/035)
|--------------------------------------------------------------------------
*/

function hkPut($test, User $user, string $uri, array $payload = []): TestResponse
{
    return $test->withHeaders(['X-API-KEY' => 'test-api-key'])->actingAs($user, 'sanctum')->putJson($uri, $payload);
}

function hkPatch($test, User $user, string $uri, array $payload = []): TestResponse
{
    return $test->withHeaders(['X-API-KEY' => 'test-api-key'])->actingAs($user, 'sanctum')->patchJson($uri, $payload);
}

/**
 * Checks a guest out of a room booked yesterday, which leaves the room dirty
 * with one check-out cleaning task.
 *
 * @return array{0: Hotel, 1: Room, 2: Task}
 */
function hkVacatedRoom($test, string $timezone = 'UTC'): array
{
    [$hotel, $type, [$room]] = fdHotel(1, $timezone);
    $test->travelTo(now()->subDay()->startOfDay()->addHours(14));
    $reservation = fdBook($hotel, $type, [$room->id], [
        'arrival_date' => now()->toDateString(),
        'departure_date' => now()->addDay()->toDateString(),
    ]);
    [$stay] = fdStays($reservation);
    fdPost($test, adminOfHotel($hotel), "/api/stays/{$stay->id}/check-in")->assertOk();
    $test->travelBack();
    $test->travelTo(now()->startOfDay()->addHours(11));
    fdPost($test, adminOfHotel($hotel), "/api/stays/{$stay->id}/check-out")->assertOk();

    $task = Task::withoutGlobalScope('hotel')->where('room_id', $room->id)->sole();

    return [$hotel->fresh(), $room->fresh(), $task];
}

function hkSetTaskStatus($test, User $user, Task $task, string $status): TestResponse
{
    return hkPut($test, $user, "/api/task/{$task->id}", ['status' => $status]);
}

/*
|--------------------------------------------------------------------------
| Activity availability and booking fixtures (SPEC-041/043)
|--------------------------------------------------------------------------
*/

/**
 * An active activity of the hotel, re-read so database defaults are loaded.
 *
 * @param  array<string, mixed>  $attributes
 */
function abActivity(Hotel $hotel, array $attributes = []): Activity
{
    return Activity::withoutGlobalScope('hotel')->findOrFail(Activity::create([
        'hotel_id' => $hotel->id,
        'name' => 'Sunset cruise',
        'price' => 50,
        'currency' => 'USD',
        'is_active' => true,
        ...$attributes,
    ])->id);
}

function abGuest(Hotel $hotel): Guest
{
    return Guest::create([
        'hotel_id' => $hotel->id,
        'external_id' => 'ext-'.Str::random(8),
        'channel' => 'booking_com',
        'first_name' => 'Guest',
        'last_name' => Str::random(5),
    ]);
}

/**
 * A booking of `$pax` people on `$date` (Y-m-d, or Y-m-d H:i for a time),
 * taken through BookingService so it is checked like any other.
 *
 * @param  array<string, mixed>  $attributes
 */
function abBook(Hotel $hotel, Activity $activity, string $date, int $pax = 1, array $attributes = []): Booking
{
    $schedule = strlen($date) > 10 ? ['scheduled_for' => $date] : ['scheduled_date' => $date];

    return app(BookingService::class)->create([
        'hotel_id' => $hotel->id,
        'guest_id' => abGuest($hotel)->id,
        'activity_id' => $activity->id,
        'item_name' => $activity->name,
        'pax' => $pax,
        'charge_model' => ChargeModel::PAY_ON_SITE->value,
        'origin' => BookingOrigin::STAFF->value,
        ...$schedule,
        ...$attributes,
    ]);
}

function abPatch($test, User $user, string $uri, array $payload = []): TestResponse
{
    return $test->withHeaders(['X-API-KEY' => 'test-api-key'])->actingAs($user, 'sanctum')->patchJson($uri, $payload);
}

/*
|--------------------------------------------------------------------------
| Guest services (SPEC 007)
|--------------------------------------------------------------------------
*/

/**
 * A hotel with its default Housekeeping and Maintenance teams and categories
 * (created on hotel creation), and its admin.
 *
 * @return array{0: User, 1: Hotel}
 */
function gsHotel(string $timezone = 'UTC'): array
{
    $hotel = avHotel($timezone);

    return [adminOfHotel($hotel), $hotel->fresh()];
}

/**
 * A guest reachable on WhatsApp and by email unless overridden.
 *
 * @param  array<string, mixed>  $attributes
 */
function gsGuest(Hotel $hotel, array $attributes = []): Guest
{
    return Guest::create([
        'hotel_id' => $hotel->id,
        'first_name' => 'Lina',
        'last_name' => 'Haddad',
        'phone_number' => '+20 100 '.random_int(1000000, 9999999),
        'email' => 'guest-'.Str::lower(Str::random(6)).'@example.com',
        'external_id' => 'ext-'.Str::random(8),
        'channel' => 'booking_com',
        ...$attributes,
    ]);
}

/**
 * A reservation for `$guest` arriving today, checked in, with one in-house
 * stay per room number.
 *
 * @param  list<string>  $roomNumbers
 */
function gsInHouse(Hotel $hotel, Guest $guest, array $roomNumbers = ['214']): Reservation
{
    $type = avType($hotel, 'Deluxe '.Str::random(4));
    $rooms = array_map(fn (string $number) => Room::create([
        'hotel_id' => $hotel->id,
        'room_type_id' => $type->id,
        'room_number' => $number,
        'status' => 'available',
        'housekeeping_status' => 'clean',
    ]), $roomNumbers);

    $reservation = ReservationCreator::create([
        'hotel_id' => $hotel->id,
        'guest_id' => $guest->id,
        'reservation_id' => 'RES-'.strtoupper(Str::random(8)),
        'arrival_date' => now($hotel->timezone)->toDateString(),
        'departure_date' => now($hotel->timezone)->addDays(3)->toDateString(),
        'status' => 'confirmed',
        'adults' => 2,
        'children' => 0,
        'reservation_value' => 600,
    ], array_map(fn (Room $room) => ['room_type_id' => $type->id, 'room_id' => $room->id], $rooms));

    foreach (fdStays($reservation) as $stay) {
        app(StayLifecycleService::class)->checkIn($stay);
    }

    return $reservation->fresh();
}

/**
 * A confirmed reservation for `$guest` arriving in 3 days, rooms unassigned.
 */
function gsUpcoming(Hotel $hotel, Guest $guest): Reservation
{
    $type = avType($hotel, 'Deluxe '.Str::random(4));
    avRooms($hotel, $type, 1);

    return ReservationCreator::create([
        'hotel_id' => $hotel->id,
        'guest_id' => $guest->id,
        'reservation_id' => 'RES-'.strtoupper(Str::random(8)),
        'arrival_date' => now($hotel->timezone)->addDays(3)->toDateString(),
        'departure_date' => now($hotel->timezone)->addDays(5)->toDateString(),
        'status' => 'confirmed',
        'adults' => 2,
        'children' => 0,
        'reservation_value' => 400,
    ], [['room_type_id' => $type->id, 'room_id' => null]]);
}

/**
 * A checked-out reservation for `$guest` that departed 30 days ago.
 */
function gsPast(Hotel $hotel, Guest $guest): Reservation
{
    $type = avType($hotel, 'Deluxe '.Str::random(4));
    avRooms($hotel, $type, 1);

    return ReservationCreator::create([
        'hotel_id' => $hotel->id,
        'guest_id' => $guest->id,
        'reservation_id' => 'RES-'.strtoupper(Str::random(8)),
        'arrival_date' => now($hotel->timezone)->subDays(33)->toDateString(),
        'departure_date' => now($hotel->timezone)->subDays(30)->toDateString(),
        'status' => 'checked_out',
        'adults' => 2,
        'children' => 0,
        'reservation_value' => 300,
    ], [['room_type_id' => $type->id, 'room_id' => null]]);
}

/**
 * An inbound WhatsApp message from `$phoneDigits` at `$at`, which opens (or,
 * when old enough, no longer opens) the 24-hour window.
 */
function gsInbound(string $phoneDigits, CarbonInterface $at): WhatsAppInboundMessage
{
    $message = WhatsAppInboundMessage::create([
        'wamid' => 'wamid.'.Str::random(16),
        'phone_number' => $phoneDigits,
        'message_type' => 'text',
        'status' => 'replied',
    ]);
    $message->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();

    return $message;
}

/**
 * Runs a Concierge tool as the AI agent, the way the WhatsApp job does.
 *
 * @param  array<string, mixed>  $args
 */
function gsRunTool(object $tool, array $args = []): string
{
    return EventLogger::asAiAgent(fn () => (string) $tool->handle(new Request($args)));
}

/**
 * Swaps the WhatsApp sender for one that records each message, and the
 * tenant scope active while it was sent. `$failures` sends throw first.
 */
function gsFakeWhatsApp(int $failures = 0): object
{
    $fake = new class($failures) extends WhatsAppMessageService
    {
        /** @var list<array{to: string, text: string, hotel_ids: ?array}> */
        public array $sent = [];

        public int $attempts = 0;

        public function __construct(public int $failures) {}

        public function send(string $to, string $text): void
        {
            $this->attempts++;

            if ($this->failures-- > 0) {
                throw new RuntimeException('Graph API unavailable');
            }

            $this->sent[] = ['to' => $to, 'text' => $text, 'hotel_ids' => TenantContext::hotelIds()];
        }
    };

    app()->instance(WhatsAppMessageService::class, $fake);

    return $fake;
}

/*
|--------------------------------------------------------------------------
| Knowledge documents and RAG (SPEC 008)
|--------------------------------------------------------------------------
*/

/**
 * A hotel and its admin.
 *
 * @return array{0: User, 1: Hotel}
 */
function knHotel(): array
{
    $hotel = avHotel();

    return [adminOfHotel($hotel), $hotel->fresh()];
}

/**
 * @param  list<Permission>  $permissions
 */
function knEmployee(Hotel $hotel, array $permissions): User
{
    return fdEmployee($hotel, $permissions);
}

function knSuperAdmin(): User
{
    return User::factory()->role(UserRole::SUPER_ADMIN)->create();
}

/**
 * The same unit vector for every input, so every passage is maximally similar
 * to every query and the tests isolate scoping, not relevance ranking.
 */
function knFakeEmbeddings(): void
{
    Embeddings::fake(function ($prompt) {
        $value = 1 / sqrt($prompt->dimensions);

        return array_fill(0, count($prompt->inputs), array_fill(0, $prompt->dimensions, $value));
    });
}

function knFixturePath(string $fixture): string
{
    return __DIR__.'/Fixtures/knowledge/'.$fixture;
}

function knUpload(string $fixture, ?string $as = null): UploadedFile
{
    $path = knFixturePath($fixture);

    return new UploadedFile($path, $as ?? $fixture, null, null, true);
}

/**
 * An indexed document with live passages, written straight to the models
 * (no pipeline run). `$hotel = null` makes it global.
 *
 * @param  list<array{location: ?string, text: string}>|null  $segments
 * @param  array<string, mixed>  $attributes
 */
function knDocument(?Hotel $hotel, array $attributes = [], ?array $segments = null): KnowledgeDocument
{
    $segments ??= [['location' => 'Page 1', 'text' => 'Checkout is at 11:00.']];

    $document = KnowledgeDocument::withoutGlobalScope('hotel')->create([
        'hotel_id' => $hotel?->id,
        'title' => 'House Rules',
        'original_filename' => 'house-rules.pdf',
        'disk' => config('knowledge.disk'),
        'path' => 'knowledge/'.($hotel?->id ?? 'global').'/'.Str::uuid().'/file.pdf',
        'mime_type' => 'application/pdf',
        'size' => 1000,
        'content_hash' => hash('sha256', Str::random(32)),
        'segments' => $segments,
        'content' => collect($segments)->map(fn ($s) => trim(($s['location'] ?? '')."\n".$s['text']))->implode("\n\n"),
        'status' => 'indexed',
        'indexed_at' => now(),
        'page_count' => count($segments),
        ...$attributes,
    ]);

    $chunks = ChunkSynchronizer::syncSegments(
        source: $document,
        segments: array_map(fn (array $segment) => Segment::fromArray($segment), $segments),
        hotelId: $document->hotel_id,
        category: $document->category?->value,
    );

    $document->forceFill(['chunk_count' => $chunks, 'index_fingerprint' => $document->inputFingerprint()])->saveQuietly();

    return $document->fresh();
}

/**
 * Fakes the vision agent: one response, `pages` as DocumentVisionAgent returns them.
 *
 * @param  list<array{page: int, text: string, description: string}>  $pages
 */
function knFakeVision(array $pages): void
{
    DocumentVisionAgent::fake([['pages' => $pages]]);
}

function knRequest($test, User $user, string $method, string $uri, array $payload = []): TestResponse
{
    return $test->withHeaders(['X-API-KEY' => 'test-api-key'])->actingAs($user, 'sanctum')->json($method, $uri, $payload);
}

function knSearch(Hotel $hotel, string $query = 'checkout', KnowledgeAudience $audience = KnowledgeAudience::STAFF): string
{
    return (string) (new KnowledgeSearchTool($hotel, $audience))->handle(new Request(['query' => $query]));
}

/*
|--------------------------------------------------------------------------
| Admin AI tools (SPEC-055) — prefix `aat`
|--------------------------------------------------------------------------
*/

/**
 * A hotel whose owner is its admin, with one room type ("Deluxe").
 *
 * @return array{0: Hotel, 1: User, 2: RoomType}
 */
function aatHotel(string $timezone = 'UTC'): array
{
    $hotel = avHotel($timezone);

    return [$hotel->fresh(), adminOfHotel($hotel), avType($hotel, 'Deluxe')];
}

/**
 * An employee holding exactly these permissions through a staff role.
 *
 * @param  list<Permission>  $permissions
 */
function aatEmployee(Hotel $hotel, array $permissions = []): User
{
    return fdEmployee($hotel, $permissions);
}

/**
 * The Admin AI tool with this name, built through the real registry and
 * guard for `$user`, exactly as the advisor gets it.
 */
function aatTool(User $user, string $name, ?string $conversationId = null, string $locale = 'en'): GuardedTool
{
    $tool = collect(AdminToolset::for($user, $conversationId, $locale))->first(fn (GuardedTool $tool) => $tool->name() === $name);

    if (! $tool) {
        throw new RuntimeException("AdminToolset has no tool named {$name}.");
    }

    return $tool;
}

/**
 * Call a tool the way the AI package does; JSON results come back decoded.
 */
function aatCall(object $tool, array $args = [], ?string $toolCallId = null): array|string
{
    $result = (string) $tool->handle(new Request($args, $toolCallId));
    $decoded = json_decode($result, true);

    return is_array($decoded) ? $decoded : $result;
}

function aatRoom(Hotel $hotel, RoomType $type, string $number, array $attributes = []): Room
{
    return Room::create([
        'hotel_id' => $hotel->id,
        'room_type_id' => $type->id,
        'room_number' => $number,
        'status' => 'available',
        'housekeeping_status' => 'clean',
        ...$attributes,
    ]);
}

function aatGuest(Hotel $hotel, array $attributes = []): Guest
{
    return gsGuest($hotel, $attributes);
}

/**
 * A reservation through ReservationCreator: one line per entry of `$roomIds`
 * (null: unassigned), arriving today for two nights unless overridden.
 *
 * @param  list<?string>  $roomIds
 */
function aatReservation(Hotel $hotel, RoomType $type, array $roomIds, array $attributes = []): Reservation
{
    return fdBook($hotel, $type, $roomIds, $attributes);
}

/**
 * One hotel's worth of records for the Admin AI tool datasets: rooms 101–103
 * (Deluxe), a guest, a reservation arriving today with one unassigned
 * Deluxe line, a task on room 101, an activity with a booking, and a draft
 * knowledge article. Names carry `$marker`, so an isolation test can tell
 * whose data a result contains.
 *
 * @return array<string, mixed>
 */
function aatSeed(string $marker = 'Alpha', string $timezone = 'UTC'): array
{
    [$hotel, $admin, $type] = aatHotel($timezone);
    $hotel->update(['name' => "{$marker} Hotel"]);

    $rooms = collect(['101', '102', '103'])->mapWithKeys(fn (string $number) => [$number => aatRoom($hotel, $type, $number)]);
    $guest = aatGuest($hotel, ['first_name' => $marker, 'last_name' => "{$marker}son"]);
    $reservation = aatReservation($hotel, $type, [null], ['guest_id' => $guest->id]);
    $task = Task::create([
        'hotel_id' => $hotel->id,
        'room_id' => $rooms['101']->id,
        'title' => "{$marker} task",
        'created_by' => 'manual',
        'status' => 'pending',
        'priority' => 'normal',
    ]);
    $activity = abActivity($hotel, ['name' => "{$marker} tour"]);
    $booking = abBook($hotel, $activity, now($hotel->timezone)->addDays(3)->toDateString(), 1, ['guest_id' => $guest->id]);
    $article = KnowledgeBaseArticle::create([
        'hotel_id' => $hotel->id,
        'title' => "{$marker} article",
        'content' => "{$marker} knowledge.",
        'status' => 'draft',
    ]);
    $recommendation = Recommendation::create([
        'hotel_id' => $hotel->id,
        'reservation_id' => $reservation->id,
        'activity_id' => $activity->id,
        'reason' => "{$marker} suggestion",
        'recommended_at' => now(),
    ]);

    return [
        'hotel' => $hotel->fresh(),
        'admin' => $admin->fresh(),
        'type' => $type,
        'marker' => $marker,
        'rooms' => $rooms,
        'guest' => $guest,
        'reservation' => $reservation,
        'code' => $reservation->reservation_id,
        'task' => $task,
        'activity' => $activity,
        'booking' => $booking,
        'article' => $article,
        'recommendation' => $recommendation,
    ];
}

/**
 * Valid arguments for each Admin AI tool against an `aatSeed()` hotel. Every
 * tool in AdminToolset must have an entry: the permission and isolation
 * datasets are built from this map, so a new tool without one fails them.
 *
 * @param  array<string, mixed>  $s
 * @return array<string, mixed>
 */
function aatArgs(string $tool, array $s): array
{
    $tz = $s['hotel']->timezone;

    return match ($tool) {
        'KnowledgeSearchTool' => ['query' => 'pool hours'],
        'GetGuestsTool' => ['search' => $s['guest']->last_name],
        'GetGuestTool' => ['guest' => $s['guest']->id],
        'GetRoomTypesTool', 'GetTaskCategoriesTool', 'GetHousekeepingBoardTool',
        'GetMaintenanceTool', 'GetActivitiesTool', 'GetStaffTool', 'GetHotelSettingsTool' => [],
        'GetReservationsTool' => ['code' => $s['code']],
        'GetReservationTool' => ['code' => $s['code']],
        'GetRoomsTool' => ['room_number' => '101'],
        'GetAvailabilityTool' => ['arrival_date' => now($tz)->toDateString(), 'departure_date' => now($tz)->addDay()->toDateString()],
        'GetStaysTool' => ['list' => 'arrivals'],
        'GetTasksTool' => ['room_number' => '101'],
        'GetBookingsTool' => ['guest' => $s['guest']->last_name],
        'GetRecommendationsForReviewTool' => ['guest' => $s['guest']->last_name],
        'DecideRecommendationTool' => ['recommendation_id' => $s['recommendation']->id, 'action' => 'approve'],
        'GetReportTool' => ['report' => 'dashboard'],
        'CreateGuestTool' => ['phone_number' => '+2010'.random_int(10000000, 99999999), 'first_name' => 'New'],
        'UpdateGuestTool' => ['guest_id' => $s['guest']->id, 'nationality' => 'FR'],
        'CreateReservationTool' => [
            'guest_phone' => $s['guest']->phone_number,
            'rooms' => [['room_type' => $s['type']->name, 'quantity' => 1]],
            'arrival_date' => now($tz)->addDays(20)->toDateString(),
            'departure_date' => now($tz)->addDays(22)->toDateString(),
        ],
        'UpdateReservationTool' => ['code' => $s['code'], 'special_requests' => 'Late arrival'],
        'CancelReservationTool' => ['code' => $s['code']],
        'AssignRoomsTool' => ['code' => $s['code'], 'assignments' => [['room_number' => '102']]],
        'MoveRoomTool' => ['code' => $s['code'], 'room_number' => '102', 'reason' => 'Noise'],
        'CheckInTool' => ['reservation_id' => $s['code']],
        'CheckOutTool' => ['reservation_id' => $s['code']],
        'NoShowTool' => ['action' => 'mark', 'reservation_id' => $s['code']],
        'CreateRoomTool' => ['room_number' => '901', 'room_type' => $s['type']->name],
        'SetHousekeepingStatusTool' => ['room_number' => '101', 'housekeeping_status' => 'dirty'],
        'SetRoomOutOfOrderTool' => ['room_number' => '103', 'reason' => 'Water leak'],
        'UpdateOutOfOrderTool' => ['room_number' => '103', 'reason' => 'Water leak, ceiling'],
        'ReturnRoomToServiceTool' => ['room_number' => '103'],
        'CreateTaskTool' => ['title' => 'Replace lamp', 'room_number' => '102'],
        'UpdateTaskTool' => ['task_id' => $s['task']->id, 'priority' => 'high'],
        'ReportTaskIssueTool' => ['task_id' => $s['task']->id, 'description' => 'Tap drips'],
        'CreateActivityTool' => ['name' => 'Kayak', 'price' => 10],
        'CreateActivityBookingTool' => ['guest' => $s['guest']->id, 'activity' => $s['activity']->name, 'scheduled_for' => now($tz)->addDays(5)->toDateString(), 'pax' => 1],
        'UpdateBookingStatusTool' => ['booking' => $s['booking']->reference, 'status' => 'confirmed'],
        'DecideBookingCancellationTool' => ['booking' => $s['booking']->reference, 'decision' => 'decline', 'note' => 'Too late to cancel.'],
        'CreateKnowledgeArticleTool' => ['title' => 'Shuttle', 'content' => 'The shuttle leaves at 9:00.', 'draft' => true],
        'UpdateKnowledgeArticleTool' => ['article_id' => $s['article']->id, 'title' => 'Renamed article'],
        default => throw new RuntimeException("aatArgs() has no arguments for {$tool}: add them."),
    };
}

/**
 * A fingerprint of one hotel's operational rows: how many, and the latest
 * change. Equal before and after means the hotel's data did not change.
 *
 * @return array<string, array{0: int, 1: mixed}>
 */
function aatFingerprint(Hotel $hotel): array
{
    $tables = ['guests', 'reservations', 'reservation_rooms', 'rooms', 'stays', 'tasks', 'bookings', 'activities', 'knowledge_base_articles', 'room_types'];

    return collect($tables)->mapWithKeys(fn (string $table) => [$table => [
        DB::table($table)->where('hotel_id', $hotel->id)->count(),
        DB::table($table)->where('hotel_id', $hotel->id)->max('updated_at'),
    ]])->all();
}

/**
 * Send one advisor chat request as the seeded hotel's admin.
 */
function aatChat($test, array $seed, array $payload)
{
    return $test->withHeaders(['X-API-KEY' => 'test-api-key'])->actingAs($seed['admin'], 'sanctum')->postJson('/api/ai-advisor/chat', $payload);
}

/**
 * Ask the advisor to cancel the seeded reservation; the fake model calls the
 * cancel tool, which pauses for confirmation.
 */
function aatPauseForCancel($test, array $seed, array $then = ['Done.'], string $message = 'Cancel it')
{
    AdminAdvisorAgent::fake([new ToolCall('call_1', 'CancelReservationTool', ['code' => $seed['code']]), ...$then]);

    return aatChat($test, $seed, ['message' => $message.' '.$seed['code']]);
}

/*
|--------------------------------------------------------------------------
| Recommendation approval and proactive Concierge (SPEC 010)
|--------------------------------------------------------------------------
*/

/**
 * A hotel in a UTC+3 timezone, so "today" and quiet hours differ from UTC.
 */
function rapHotel(string $timezone = 'Asia/Riyadh'): Hotel
{
    return avHotel($timezone)->fresh();
}

function rapAdmin(Hotel $hotel): User
{
    return adminOfHotel($hotel);
}

/**
 * @param  list<Permission>  $permissions
 */
function rapEmployee(Hotel $hotel, array $permissions = []): User
{
    return fdEmployee($hotel, $permissions);
}

/**
 * A random room number not yet used in the hotel. A plain random number
 * collides on rooms_hotel_id_room_number_unique when a test creates many
 * stays in one hotel.
 */
function rapFreeRoomNumber(Hotel $hotel): string
{
    do {
        $number = (string) random_int(1000, 9999);
    } while (Room::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->where('room_number', $number)->exists());

    return $number;
}

/**
 * A guest reachable on WhatsApp, in-house since yesterday (hotel time) and
 * leaving in four days, with one stay per room number.
 *
 * @param  array<string, mixed>  $guest
 * @return array{0: Guest, 1: Reservation, 2: Stay}
 */
function rapInHouseStay(Hotel $hotel, array $guest = [], ?array $roomNumbers = null): array
{
    $guest = gsGuest($hotel, ['preferred_language' => 'en', ...$guest]);
    $type = avType($hotel, 'Deluxe '.Str::random(4));
    $roomNumbers ??= [rapFreeRoomNumber($hotel)];
    $rooms = array_map(fn (string $number) => aatRoom($hotel, $type, $number), $roomNumbers);

    $reservation = ReservationCreator::create([
        'hotel_id' => $hotel->id,
        'guest_id' => $guest->id,
        'reservation_id' => 'RES-'.strtoupper(Str::random(8)),
        'arrival_date' => now($hotel->timezone)->subDay()->toDateString(),
        'departure_date' => now($hotel->timezone)->addDays(4)->toDateString(),
        'status' => 'confirmed',
        'adults' => 2,
        'children' => 0,
        'reservation_value' => 900,
    ], array_map(fn (Room $room) => ['room_type_id' => $type->id, 'room_id' => $room->id], $rooms));

    $stays = fdStays($reservation);

    foreach ($stays as $stay) {
        app(StayLifecycleService::class)->checkIn($stay);
        $stay->forceFill(['checked_in_at' => now()->subDay()])->saveQuietly();
    }

    return [$guest->fresh(), $reservation->fresh(), $stays[0]->fresh()];
}

function rapActivity(Hotel $hotel, string $name = 'Snorkeling'): Activity
{
    return abActivity($hotel, ['name' => $name, 'description' => "{$name} with a guide."]);
}

/**
 * A recommendation for this reservation, approved unless told otherwise.
 *
 * @param  array<string, mixed>  $overrides
 */
function rapRecommendation(Reservation $reservation, Activity $activity, string $status = 'approved', array $overrides = []): Recommendation
{
    $recommendation = Recommendation::create([
        'hotel_id' => $reservation->hotel_id,
        'reservation_id' => $reservation->id,
        'activity_id' => $activity->id,
        'reason' => 'Suits this guest',
        'predicted_confidence' => 0.8,
        'priority' => 1,
        'recommended_at' => now()->subHour(),
        'source' => 'staff_request',
    ]);
    // Overrides may name columns no client can write (delivered_at,
    // pitch_decision_id), so they are forced.
    $recommendation->forceFill(['status' => $status, ...$overrides])->saveQuietly();

    return $recommendation->fresh('activity');
}

/**
 * A guest message at `$at`, which opens the 24-hour WhatsApp window.
 */
function rapInbound(Guest $guest, CarbonInterface $at): WhatsAppInboundMessage
{
    return gsInbound(PhoneNumber::digits($guest->phone_number), $at);
}

function rapRequest($test, User $user, string $method, string $uri, array $payload = []): TestResponse
{
    return $test->withHeaders(['X-API-KEY' => 'test-api-key'])->actingAs($user, 'sanctum')->json($method, $uri, $payload);
}

/**
 * Pitching on, the WhatsApp API faked, and the turn classifier answering
 * with `$opening`, quoting `$quote` from the guest's message.
 */
function rapPitchingOn(string $opening = 'evening_plans', string $quote = 'this evening'): void
{
    config([
        'pitching.enabled' => true,
        'services.whatsapp.phone_number_id' => 'test-phone-number-id',
        'services.whatsapp.access_token' => 'test-access-token',
    ]);
    Http::fake(['graph.facebook.com/*/messages' => Http::response(['messages' => [['id' => 'wamid.test']]], 200)]);
    rapClassifierSays($opening, $quote);
}

function rapClassifierSays(string $opening = 'evening_plans', string $quote = 'this evening'): void
{
    TurnSignalAgent::fake(fn () => [
        'complaint' => false,
        'opening' => $opening,
        'interest_category_id' => null,
        'evidence_quote' => $quote,
    ]);
}

/**
 * One guest turn's pitching decision, as the WhatsApp job makes it.
 */
function rapTurn(Guest $guest, Reservation $reservation, string $message = 'Any plans for this evening?'): PitchTurn
{
    return app(PitchCoordinator::class)->begin($guest, $guest->hotel, $reservation, $message, null);
}

/**
 * Stage the turn's offer through the pitch tool and deliver it, as a sent
 * reply would: the guest has now been pitched it.
 */
function rapPitch(Guest $guest, Reservation $reservation, string $message = 'Any plans for this evening?', string $words = 'this evening'): PitchTurn
{
    $turn = rapTurn($guest, $reservation, $message);
    $result = (string) (new PitchActivityTool($turn, $reservation->stay))->handle(new Request(['guest_words' => $words]));

    if (! str_starts_with($result, 'Staged')) {
        throw new RuntimeException("Nothing was pitched: {$result}");
    }

    app(PitchCoordinator::class)->delivered($guest, $turn->decision->decided_at->copy()->subSecond(), 'How about '.$turn->staged()->name.'?');

    return $turn;
}

/**
 * The guest's answer to a pitch, recorded the way the Concierge does.
 */
function rapGuestSays(PitchTurn $turn, Reservation $reservation, string $action): void
{
    EventLogger::asAiAgent(fn () => (new UpdateRecommendationTool($reservation))->handle(new Request([
        'recommendation_id' => $turn->staged()->recommendationId,
        'action' => $action,
        'evidence_quote' => 'no thanks',
        'confidence' => 0.9,
    ])));
}

/**
 * Proactive messaging switched on for the hotel, with any settings changed.
 *
 * @param  array<string, mixed>  $settings
 */
function rapProactiveOn(Hotel $hotel, array $settings = []): Hotel
{
    // Spec 039: the hotel's own proactive values, in its settings JSON,
    // replacing whatever it had (the defaults with these changes).
    $stored = (array) ($hotel->settings ?? []);
    $stored['ai_concierge']['proactive'] = ProactiveSettings::merge(
        ProactiveSettings::defaults(),
        ['enabled' => true, ...$settings],
    );
    $hotel->forceFill(['settings' => $stored])->save();

    return $hotel->fresh();
}

/**
 * Run the trigger sweep, which also sends what is due (the test queue is sync).
 */
function rapSweep(): void
{
    app()->call([new EvaluateProactiveTriggersJob, 'handle']);
}

/**
 * @return Collection<int, ProactiveMessage>
 */
function rapProactiveRows(Guest $guest)
{
    return ProactiveMessage::withoutGlobalScope('hotel')->where('guest_id', $guest->id)->orderBy('created_at')->get();
}

/*
|--------------------------------------------------------------------------
| Conversations, guest memories and AI audit (SPEC 011)
|--------------------------------------------------------------------------
*/

function cmaHotel(string $timezone = 'Asia/Riyadh'): Hotel
{
    return rapHotel($timezone);
}

function cmaAdmin(Hotel $hotel): User
{
    return adminOfHotel($hotel);
}

/**
 * @param  list<Permission>  $permissions
 */
function cmaEmployee(Hotel $hotel, array $permissions = []): User
{
    return fdEmployee($hotel, $permissions);
}

/**
 * A guest's Concierge conversation written straight into the laravel/ai
 * tables, the shape the package store writes.
 *
 * @param  list<array{role: string, content: string, at?: CarbonInterface, proactive?: bool, tool_calls?: array, attachments?: array}>  $messages
 */
function cmaGuestConversation(Guest $guest, array $messages): string
{
    return cmaConversation($guest->getMorphClass(), $guest->id, $messages);
}

function cmaStaffConversation(User $user, array $messages = [['role' => 'user', 'content' => 'Show me arrivals']]): string
{
    return cmaConversation($user->getMorphClass(), $user->id, $messages);
}

/**
 * @param  list<array<string, mixed>>  $messages
 */
function cmaConversation(string $participantType, string $participantId, array $messages): string
{
    $id = (string) Str::uuid7();
    $first = $messages[0]['at'] ?? now()->subHour();
    $last = end($messages)['at'] ?? now();

    DB::table('agent_conversations')->insert([
        'id' => $id,
        'participant_type' => $participantType,
        'participant_id' => $participantId,
        'title' => 'Conversation',
        'created_at' => $first,
        'updated_at' => $last,
    ]);

    foreach (array_values($messages) as $i => $message) {
        $at = $message['at'] ?? now()->subMinutes(count($messages) - $i);

        DB::table('agent_conversation_messages')->insert([
            'id' => (string) Str::uuid7(),
            'conversation_id' => $id,
            'participant_type' => $participantType,
            'participant_id' => $participantId,
            'agent' => 'App\Ai\Agents\GuestConciergeAgent',
            'role' => $message['role'],
            'content' => $message['content'],
            'attachments' => json_encode($message['attachments'] ?? []),
            'tool_calls' => json_encode($message['tool_calls'] ?? []),
            'tool_results' => '[]',
            'usage' => json_encode(['input_tokens' => 10]),
            'meta' => json_encode(($message['proactive'] ?? false) ? ['proactive' => true] : []),
            'approval_state' => null,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    return $id;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function cmaMemory(Guest $guest, array $overrides = []): GuestMemory
{
    return GuestMemory::create([
        'hotel_id' => $guest->hotel_id,
        'guest_id' => $guest->id,
        'category' => 'preference',
        'content' => 'Prefers a quiet room away from the lift.',
        'language' => 'en',
        'confidence' => 'high',
        'source_stay_id' => $guest->stays()->value('id'),
        'extracted_at' => now()->subDay(),
        ...$overrides,
    ]);
}

function cmaRequest($test, User $user, string $method, string $uri, array $payload = []): TestResponse
{
    return rapRequest($test, $user, $method, $uri, $payload);
}

/**
 * The tool of this class an agent hands its model, whether it reaches the
 * model as it is or wrapped for auditing (SPEC-083: every write tool is).
 *
 * @param  iterable<object>  $tools
 * @param  class-string  $class
 */
function toolOfClass(iterable $tools, string $class): ?object
{
    return collect($tools)->first(fn (object $tool) => ($tool instanceof AuditedTool || $tool instanceof GuardedTool ? $tool->inner() : $tool) instanceof $class);
}

/**
 * The class each tool in the list really is, wrapped or not.
 *
 * @param  iterable<object>  $tools
 * @return list<class-string>
 */
function toolClasses(iterable $tools): array
{
    return collect($tools)->map(fn (object $tool) => ($tool instanceof AuditedTool || $tool instanceof GuardedTool ? $tool->inner() : $tool)::class)->values()->all();
}

/*
|--------------------------------------------------------------------------
| Reservation import fixtures (SPEC-100/101)
|--------------------------------------------------------------------------
*/

/**
 * A CSV upload with any header row. Values containing a comma, quote or
 * newline are quoted.
 *
 * @param  list<string>  $header
 * @param  list<list<mixed>>  $rows
 */
function imCsv(array $header, array $rows, string $name = 'reservations.csv'): UploadedFile
{
    $line = fn (array $values) => implode(',', array_map(function (mixed $value): string {
        $value = (string) $value;

        return preg_match('/[",\n]/', $value) ? '"'.str_replace('"', '""', $value).'"' : $value;
    }, $values));

    $path = tempnam(sys_get_temp_dir(), 'import').'.csv';
    file_put_contents($path, implode("\n", [$line($header), ...array_map($line, $rows)]));

    return new UploadedFile($path, $name, 'text/csv', null, true);
}

/**
 * An admin and their hotel, with a country code for phone normalization.
 *
 * @return array{0: User, 1: Hotel}
 */
function imHotel(string $timezone = 'UTC', ?string $countryCode = 'EG'): array
{
    [$admin, $hotel] = adminWithHotel();
    $hotel->update(['timezone' => $timezone, 'country_code' => $countryCode]);

    return [$admin, $hotel->fresh()];
}

function imUpload($test, User $user, UploadedFile $file, array $fields = []): TestResponse
{
    return $test->withHeaders(apiHeaders())
        ->actingAs($user, 'sanctum')
        ->post('/api/reservation/import', ['file' => $file, ...$fields], ['Accept' => 'application/json']);
}

/**
 * The import after its jobs have run. On the sync queue the upload already
 * ran them; an import left queued or running (a faked queue) is run here by
 * calling the jobs' handlers directly, write chunk after write chunk.
 */
function imRun(ReservationImport|string $import): ReservationImport
{
    $id = $import instanceof ReservationImport ? $import->id : $import;
    $find = fn () => TenantContext::withoutScope(fn () => ReservationImport::findOrFail($id));

    if ($find()->status === ImportStatus::QUEUED) {
        app()->call([new PrepareReservationImportJob($id), 'handle']);
    }

    for ($chunks = 0; $find()->status === ImportStatus::RUNNING && $chunks < 1000; $chunks++) {
        app()->call([new WriteReservationImportJob($id), 'handle']);
    }

    return $find();
}

/** The upload's import, run to its end. */
function imImport($test, User $user, UploadedFile $file, array $fields = []): ReservationImport
{
    $response = imUpload($test, $user, $file, $fields)->assertStatus(202);

    return imRun($response->json('body.id'));
}

/**
 * Row results of an import, keyed by row number.
 *
 * @return Collection<int, ReservationImportRow>
 */
function imRows(ReservationImport $import): Collection
{
    return TenantContext::withoutScope(fn () => ReservationImportRow::where('reservation_import_id', $import->id)
        ->orderBy('row_number')->get()->keyBy('row_number'));
}

/**
 * A temp .xlsx holding $rows as written, title lines included (016). Values
 * that are DateTimeInterface become real date cells.
 *
 * @param  list<list<mixed>>  $rows
 */
function imXlsx(array $rows, string $name = 'reservations.xlsx'): UploadedFile
{
    $book = new Spreadsheet;
    $sheet = $book->getActiveSheet();

    foreach ($rows as $r => $row) {
        foreach (array_values($row) as $c => $value) {
            $cell = Coordinate::stringFromColumnIndex($c + 1).($r + 1);
            if ($value instanceof DateTimeInterface) {
                $sheet->setCellValue($cell, Date::PHPToExcel($value));
                $sheet->getStyle($cell)->getNumberFormat()->setFormatCode('dd/mm/yyyy');
            } elseif ($value !== null) {
                $sheet->setCellValueExplicit($cell, (string) $value, DataType::TYPE_STRING);
            }
        }
    }

    $path = tempnam(sys_get_temp_dir(), 'import').'.xlsx';
    (new Xlsx($book))->save($path);

    return new UploadedFile($path, $name, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
}

function imPreview($test, User $user, UploadedFile $file, array $fields = []): TestResponse
{
    return $test->withHeaders(apiHeaders())
        ->actingAs($user, 'sanctum')
        ->post('/api/reservation/import-previews', ['file' => $file, ...$fields], ['Accept' => 'application/json']);
}

function imConfirm($test, User $user, string $previewId, array $body): TestResponse
{
    return $test->withHeaders(apiHeaders())
        ->actingAs($user, 'sanctum')
        ->postJson("/api/reservation/import-previews/{$previewId}/confirm", $body);
}

/*
| Tenant fixtures shared by TenantIsolationTest and CrossTenantRouteTest (spec 017).
*/

function makeHotel(): Hotel
{
    $owner = User::factory()->role(UserRole::ADMIN)->create();
    $hotel = Hotel::create([
        'name' => 'Hotel '.uniqid(),
        'slug' => 'hotel-'.uniqid(),
        'currency' => 'USD',
    ]);
    $owner->update(['hotel_id' => $hotel->id]);

    return $hotel;
}

/**
 * The admin based at a hotel, which every makeHotel()-style fixture has.
 */
function adminOfHotel(Hotel $hotel): User
{
    return $hotel->users()->where('role', UserRole::ADMIN)->orderBy('created_at')->firstOrFail();
}

/**
 * One row-factory per tenant-owned model, each producing a row that belongs
 * to the given hotel. Covers every model using the BelongsToHotel trait —
 * not just the eight the plan named explicitly, since Team, ActivityCategory,
 * TaskCategory, Recommendation, KnowledgeChunk, and WhatsAppDevice also carry
 * a hotel_id and are just as exposed to cross-tenant leakage if unscoped.
 */
function tenantOwnedModelFactories(): array
{
    return [
        // An admin's dashboard chat with the Advisor (spec 043). The row is the
        // laravel/ai package's, so it is built whole rather than mass-assigned.
        AdvisorConversation::class => fn (Hotel $hotel) => AdvisorConversation::forceCreate([
            'id' => (string) Str::uuid7(),
            'participant_type' => adminOfHotel($hotel)->getMorphClass(),
            'participant_id' => adminOfHotel($hotel)->id,
            'hotel_id' => $hotel->id,
            'channel' => ConversationChannel::WEB,
            'title' => 'Advisor chat',
        ]),
        Guest::class => fn (Hotel $hotel) => Guest::create([
            'hotel_id' => $hotel->id,
            'external_id' => 'ext-'.uniqid(),
            'channel' => 'booking_com',
        ]),
        Reservation::class => function (Hotel $hotel) {
            $guest = Guest::create(['hotel_id' => $hotel->id, 'external_id' => 'ext-'.uniqid(), 'channel' => 'booking_com']);

            return Reservation::create([
                'hotel_id' => $hotel->id,
                'guest_id' => $guest->id,
                'reservation_id' => 'RES-'.uniqid(),
                'arrival_date' => '2026-09-01',
                'departure_date' => '2026-09-04',
                'status' => 'confirmed',
            ]);
        },
        ReservationGuest::class => function (Hotel $hotel) {
            $guest = Guest::create(['hotel_id' => $hotel->id, 'external_id' => 'ext-'.uniqid(), 'channel' => 'booking_com']);
            $reservation = Reservation::create([
                'hotel_id' => $hotel->id,
                'guest_id' => $guest->id,
                'reservation_id' => 'RES-'.uniqid(),
                'arrival_date' => '2026-09-01',
                'departure_date' => '2026-09-04',
                'status' => 'confirmed',
            ]);

            return ReservationGuest::create([
                'hotel_id' => $hotel->id,
                'reservation_id' => $reservation->id,
                'guest_id' => $guest->id,
                'is_primary' => true,
            ]);
        },
        ReservationRoom::class => fn (Hotel $hotel) => createReservationWithRooms($hotel, [[]])
            ->reservationRooms()->first(),
        ReservationImport::class => fn (Hotel $hotel) => ReservationImport::create([
            'hotel_id' => $hotel->id,
            'file_name' => 'reservations.csv',
            'status' => 'completed',
            'date_order' => 'day_first',
        ]),
        ReservationImportRow::class => fn (Hotel $hotel) => ReservationImportRow::create([
            'hotel_id' => $hotel->id,
            'reservation_import_id' => ReservationImport::create(['hotel_id' => $hotel->id, 'file_name' => 'r.csv', 'status' => 'completed', 'date_order' => 'day_first'])->id,
            'row_number' => 2,
            'outcome' => 'invalid',
            'stage' => 'validate',
        ]),
        ReservationImportDraft::class => fn (Hotel $hotel) => ReservationImportDraft::create([
            'hotel_id' => $hotel->id,
            'reservation_import_id' => ReservationImport::create(['hotel_id' => $hotel->id, 'file_name' => 'r.csv', 'status' => 'running', 'date_order' => 'day_first'])->id,
            'position' => 2,
            'payload' => [],
        ]),
        ReservationImportPreview::class => fn (Hotel $hotel) => ReservationImportPreview::create([
            'hotel_id' => $hotel->id,
            'file_name' => 'r.csv',
            'file_path' => "reservation-import-previews/{$hotel->id}/r.csv",
            'expires_at' => now()->addDay(),
        ]),
        ImportUpload::class => fn (Hotel $hotel) => ImportUpload::create([
            'hotel_id' => $hotel->id,
            'kind' => 'rooms',
            'file_name' => 'rooms.csv',
            'file_path' => "imports/{$hotel->id}/rooms.csv",
            'sheets' => [['name' => '', 'last_row' => 2, 'rows' => [['Room number'], ['101']]]],
            'expires_at' => now()->addDay(),
        ]),
        ImportMatch::class => fn (Hotel $hotel) => ImportMatch::create([
            'hotel_id' => $hotel->id,
            'kind' => 'rooms',
            'header_row' => 1,
            'columns' => ['rm' => 'room_number'],
            'names' => [],
        ]),
        ReservationImportMapping::class => fn (Hotel $hotel) => ReservationImportMapping::create([
            'hotel_id' => $hotel->id,
            'header_row' => 1,
            'columns' => ['arrival' => 'arrival_date'],
        ]),
        Room::class => fn (Hotel $hotel) => Room::create([
            'hotel_id' => $hotel->id,
            'room_type_id' => roomTypeIdFor($hotel),
            'room_number' => '101',
        ]),
        Stay::class => function (Hotel $hotel) {
            $guest = Guest::create(['hotel_id' => $hotel->id, 'external_id' => 'ext-'.uniqid(), 'channel' => 'booking_com']);

            return Stay::create([
                'hotel_id' => $hotel->id,
                'guest_id' => $guest->id,
                'planned_arrival_date' => '2026-09-01',
                'planned_departure_date' => '2026-09-04',
            ]);
        },
        // Pitch decisions quote the guest's own words, so another hotel
        // seeing them is a privacy leak as well as a tenancy one.
        PitchDecision::class => function (Hotel $hotel) {
            $guest = Guest::create(['hotel_id' => $hotel->id, 'external_id' => 'ext-'.uniqid(), 'channel' => 'booking_com']);

            return PitchDecision::create([
                'hotel_id' => $hotel->id,
                'guest_id' => $guest->id,
                'eligible' => false,
                'gates' => [],
                'opening_quote' => 'what can we do tonight',
                'rules_version' => '1.0',
                'decided_at' => now(),
            ]);
        },
        ActivityCategory::class => fn (Hotel $hotel) => ActivityCategory::create([
            'hotel_id' => $hotel->id,
            'name' => 'Category',
        ]),
        Activity::class => fn (Hotel $hotel) => Activity::create([
            'hotel_id' => $hotel->id,
            'name' => 'Diving',
            'price' => 10,
        ]),
        Task::class => fn (Hotel $hotel) => Task::create([
            'hotel_id' => $hotel->id,
            'title' => 'Clean room',
        ]),
        AiInsights::class => fn (Hotel $hotel) => AiInsights::create([
            'hotel_id' => $hotel->id,
            'title' => 'Insight',
            'description' => 'Description',
            'category' => 'general',
            'insight_type' => 'general',
        ]),
        KnowledgeBaseArticle::class => fn (Hotel $hotel) => KnowledgeBaseArticle::create([
            'hotel_id' => $hotel->id,
            'title' => 'Article',
            'content' => 'Content',
        ]),
        HotelPolicy::class => fn (Hotel $hotel) => HotelPolicy::create([
            'hotel_id' => $hotel->id,
            'title' => 'Policy',
            'content' => 'Content',
        ]),
        TaskCategory::class => fn (Hotel $hotel) => TaskCategory::create([
            'hotel_id' => $hotel->id,
            'name' => 'Housekeeping',
        ]),
        Team::class => fn (Hotel $hotel) => Team::create([
            'hotel_id' => $hotel->id,
            'name' => 'Team '.uniqid(),
        ]),
        Recommendation::class => function (Hotel $hotel) {
            $activity = Activity::create(['hotel_id' => $hotel->id, 'name' => 'Diving', 'price' => 10]);

            return Recommendation::create([
                'hotel_id' => $hotel->id,
                'activity_id' => $activity->id,
            ]);
        },
        Sale::class => fn (Hotel $hotel) => makeSale($hotel),
        Booking::class => function (Hotel $hotel) {
            $guest = Guest::create(['hotel_id' => $hotel->id, 'external_id' => 'ext-'.uniqid(), 'channel' => 'booking_com']);

            return app(BookingService::class)->create([
                'hotel_id' => $hotel->id,
                'guest_id' => $guest->id,
                'item_name' => 'Sunset dive',
                'charge_model' => 'pay_on_site',
                'origin' => 'guest_request',
            ]);
        },
        // What a guest was told about a booking (spec 048).
        BookingUpdate::class => function (Hotel $hotel) {
            $booking = tenantOwnedModelFactories()[Booking::class]($hotel);

            return BookingUpdate::create([
                'hotel_id' => $hotel->id,
                'booking_id' => $booking->id,
                'guest_id' => $booking->guest_id,
                'batch_id' => (string) Str::uuid(),
                'kind' => 'confirmed',
            ]);
        },
        RecommendationOutcome::class => function (Hotel $hotel) {
            $activity = Activity::create(['hotel_id' => $hotel->id, 'name' => 'Diving', 'price' => 10]);
            $recommendation = Recommendation::create([
                'hotel_id' => $hotel->id,
                'activity_id' => $activity->id,
            ]);

            return app(RecommendationOutcomeService::class)->record(
                $recommendation,
                OutcomeType::DELIVERED,
                AttributionMethod::STAFF,
            );
        },
        EventLog::class => function (Hotel $hotel) {
            $guest = Guest::create(['hotel_id' => $hotel->id, 'external_id' => 'ext-'.uniqid(), 'channel' => 'booking_com']);

            return EventLog::create([
                'hotel_id' => $hotel->id,
                'event_type' => 'guest.created',
                'subject_type' => $guest->getMorphClass(),
                'subject_id' => $guest->id,
                'actor_kind' => 'system',
                'occurred_at' => now(),
            ]);
        },
        KnowledgeChunk::class => function (Hotel $hotel) {
            $policy = HotelPolicy::create(['hotel_id' => $hotel->id, 'title' => 'Policy', 'content' => 'Content']);

            return KnowledgeChunk::create([
                'chunkable_type' => HotelPolicy::class,
                'chunkable_id' => $policy->id,
                'hotel_id' => $hotel->id,
                'content' => 'Chunk content',
                'embedding' => array_fill(0, 1536, 0.0),
            ]);
        },
        KnowledgeDocument::class => fn (Hotel $hotel) => KnowledgeDocument::create([
            'hotel_id' => $hotel->id,
            'title' => 'House Rules',
            'original_filename' => 'rules.pdf',
            'path' => 'knowledge/'.$hotel->id.'/doc/rules.pdf',
            'mime_type' => 'application/pdf',
            'size' => 10,
            'content_hash' => hash('sha256', uniqid()),
        ]),
        ProactiveMessage::class => function (Hotel $hotel) {
            $guest = Guest::create(['hotel_id' => $hotel->id, 'external_id' => 'ext-'.uniqid(), 'channel' => 'booking_com']);

            return tap((new ProactiveMessage)->forceFill([
                'hotel_id' => $hotel->id,
                'guest_id' => $guest->id,
                'trigger' => 'first_morning',
                'event_key' => 'first_morning:'.uniqid(),
                'status' => 'scheduled',
                'due_at' => now(),
                'valid_until' => now()->addHours(3),
            ]))->save();
        },
        GuestMemory::class => function (Hotel $hotel) {
            $guest = Guest::create(['hotel_id' => $hotel->id, 'external_id' => 'ext-'.uniqid(), 'channel' => 'booking_com']);

            return cmaMemory($guest);
        },
        GuestMemoryExtraction::class => function (Hotel $hotel) {
            $reservation = Reservation::create([
                'hotel_id' => $hotel->id,
                'guest_id' => Guest::create(['hotel_id' => $hotel->id, 'external_id' => 'ext-'.uniqid(), 'channel' => 'booking_com'])->id,
                'reservation_id' => 'RES-'.uniqid(),
                'arrival_date' => now()->toDateString(),
                'departure_date' => now()->addDay()->toDateString(),
                'status' => 'confirmed',
            ]);

            return GuestMemoryExtraction::create([
                'hotel_id' => $hotel->id,
                'guest_id' => $reservation->guest_id,
                'reservation_id' => $reservation->id,
                'status' => 'extracted',
            ]);
        },
        RoomType::class => fn (Hotel $hotel) => avType($hotel, 'Type '.uniqid()),
        StaffRole::class => fn (Hotel $hotel) => StaffRole::create([
            'hotel_id' => $hotel->id,
            'name' => 'Role '.uniqid(),
            'permissions' => [],
        ]),
        HousekeepingDayRun::class => fn (Hotel $hotel) => HousekeepingDayRun::create([
            'hotel_id' => $hotel->id,
            'day' => now()->toDateString(),
            'rooms_dirtied' => 0,
            'tasks_created' => 0,
        ]),
        WhatsAppDevice::class => function (Hotel $hotel) {
            $user = User::factory()->role(UserRole::EMPLOYEE)->create();

            return WhatsAppDevice::create([
                'user_id' => $user->id,
                'hotel_id' => $hotel->id,
                'wa_user_id' => 'wa-'.uniqid(),
                'phone_number' => '2010'.random_int(1000000, 9999999),
                'status' => 'active',
            ]);
        },
    ];
}

/*
| Which generic cross-tenant rule (spec 017, research R2) can drive a route:
| 'super_admin' (routes/superadmin.php: a hotel admin is refused),
| 'index' (GET, no parameters), 'bound' (every route parameter binds to a
| tenant-owned model), 'foreign_key' (POST/PUT/PATCH with no parameters whose
| form request names a tenant model by *_id), or null when none can — those
| routes are listed in tests/Inventory/entry_points.php with their own test.
*/
function crossTenantRuleFor(Route $route, string $method): ?string
{
    if ($route->uri() === 'api/whatsapp') {
        return null;
    }

    // routes/superadmin.php is cross-account by design; what matters is that a
    // hotel admin can never reach it.
    if (in_array('super_admin', $route->gatherMiddleware(), true)) {
        return 'super_admin';
    }

    $parameters = $route->parameterNames();

    if ($parameters === []) {
        if ($method === 'GET') {
            return 'index';
        }

        return in_array($method, ['POST', 'PUT', 'PATCH'], true) && crossTenantForeignKeys($route) !== []
            ? 'foreign_key'
            : null;
    }

    return count(crossTenantBoundModels($route)) === count($parameters) ? 'bound' : null;
}

/**
 * Route parameter name => tenant-owned model class, for parameters bound to
 * a model that tenantOwnedModelFactories() can build.
 *
 * @return array<string, class-string>
 */
function crossTenantBoundModels(Route $route): array
{
    $factories = tenantOwnedModelFactories();
    $bound = [];

    // Laravel binds {activity_category} to $activityCategory, so match camel-cased.
    $names = collect($route->parameterNames())->mapWithKeys(fn (string $name) => [Str::camel($name) => $name]);

    foreach ($route->signatureParameters(['subClass' => Model::class]) as $parameter) {
        $class = $parameter->getType()?->getName();

        if ($names->has($parameter->getName()) && isset($factories[$class])) {
            $bound[$names->get($parameter->getName())] = $class;
        }
    }

    return $bound;
}

/**
 * Request field => tenant-owned model class, for top-level *_id rules in the
 * route's form request (guest_id → Guest, room_type_id → RoomType, …).
 *
 * @return array<string, class-string>
 */
function crossTenantForeignKeys(Route $route): array
{
    $factories = tenantOwnedModelFactories();
    $keys = [];

    foreach ($route->signatureParameters(['subClass' => FormRequest::class]) as $parameter) {
        try {
            // rules() may read the route or the request, so give it a stub
            // request bound to this route rather than resolving it bare.
            $class = $parameter->getType()->getName();
            $request = $class::createFrom(Illuminate\Http\Request::create('/'.$route->uri(), 'POST'));
            $request->setContainer(app())->setRouteResolver(fn () => $route);
            $rules = $request->rules();
        } catch (Throwable) {
            continue;
        }

        foreach (array_keys($rules) as $field) {
            if (preg_match('/^([a-z_]+)_id$/', $field, $match)) {
                $class = 'App\\Models\\'.Str::studly($match[1]);

                if (isset($factories[$class])) {
                    $keys[$field] = $class;
                }
            }
        }
    }

    return $keys;
}

/*
|--------------------------------------------------------------------------
| Reservation voucher fixtures (SPEC-013)
|--------------------------------------------------------------------------
*/

/**
 * A confirmed reservation with `$rooms` room-type lines, a primary guest
 * (named, with email and language) and one other guest, one child aged 7,
 * special requests and a total.
 *
 * @param  array<string, mixed>  $attributes  reservation columns
 * @param  array<string, mixed>  $primary  primary guest columns
 */
function vcReservation(Hotel $hotel, array $attributes = [], int $rooms = 2, array $primary = []): Reservation
{
    $guest = Guest::create([
        'hotel_id' => $hotel->id,
        'first_name' => 'Layla',
        'last_name' => 'Haddad',
        'email' => 'layla@example.com',
        'preferred_language' => 'en',
        'external_id' => 'ext-'.Str::random(8),
        'channel' => 'booking_com',
        ...$primary,
    ]);
    $other = Guest::create([
        'hotel_id' => $hotel->id,
        'first_name' => 'Omar',
        'last_name' => 'Haddad',
        'external_id' => 'ext-'.Str::random(8),
        'channel' => 'booking_com',
    ]);

    $reservation = createReservationWithRooms($hotel, array_fill(0, $rooms, []), [
        'guest_id' => $guest->id,
        'reservation_id' => 'RES-'.strtoupper(Str::random(6)),
        'arrival_date' => '2026-12-10',
        'departure_date' => '2026-12-13',
        'adults' => 2,
        'children' => 1,
        'children_ages' => [7],
        'special_requests' => 'Late arrival around midnight',
        'reservation_value' => 750,
        'currency' => 'USD',
        ...$attributes,
    ]);

    ReservationGuest::create(['hotel_id' => $hotel->id, 'reservation_id' => $reservation->id, 'guest_id' => $guest->id, 'is_primary' => true]);
    ReservationGuest::create(['hotel_id' => $hotel->id, 'reservation_id' => $reservation->id, 'guest_id' => $other->id, 'is_primary' => false]);

    return $reservation->fresh();
}

/**
 * A real image upload of the given size and type, written with GD (the fake
 * image helper cannot produce WebP). `$transparent` fills a PNG with a
 * fully transparent background.
 */
function vcImage(int $width = 2480, int $height = 3508, string $type = 'png', bool $transparent = false): UploadedFile
{
    $image = imagecreatetruecolor($width, $height);

    if ($transparent) {
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
    } else {
        imagefill($image, 0, 0, imagecolorallocate($image, 230, 240, 250));
    }

    $path = tempnam(sys_get_temp_dir(), 'vc').'.'.$type;
    match ($type) {
        'png' => imagepng($image, $path),
        'jpg', 'jpeg' => imagejpeg($image, $path),
        'webp' => imagewebp($image, $path),
        'gif' => imagegif($image, $path),
    };
    imagedestroy($image);

    $mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif'][$type];

    return new UploadedFile($path, "template.{$type}", $mime, null, true);
}

/**
 * @param  list<Permission>  $permissions
 */
function vcEmployee(Hotel $hotel, array $permissions): User
{
    return fdEmployee($hotel, $permissions);
}

function vcPost($test, User $user, string $uri, array $payload = []): TestResponse
{
    return fdPost($test, $user, $uri, $payload);
}

function vcGet($test, User $user, string $uri): TestResponse
{
    return fdGet($test, $user, $uri);
}

function vcPdfText(string $pdf): string
{
    return (new Parser)->parseContent($pdf)->getText();
}

/*
|--------------------------------------------------------------------------
| Suspension (spec 024)
|--------------------------------------------------------------------------
*/

function spSuspend(Hotel|HotelGroup $record): void
{
    $record->newQueryWithoutScopes()->whereKey($record->getKey())->update(['suspended_at' => now(), 'suspended_reason' => 'Unpaid invoice']);
    $record->refresh();
}

function spReactivate(Hotel|HotelGroup $record): void
{
    $record->newQueryWithoutScopes()->whereKey($record->getKey())->update(['suspended_at' => null, 'suspended_by' => null, 'suspended_reason' => null]);
    $record->refresh();
}

/**
 * An account with two hotels.
 *
 * @return array{0: HotelGroup, 1: Hotel, 2: Hotel}
 */
function spAccount(string $slug = 'acme'): array
{
    $account = HotelGroup::create(['name' => $slug, 'slug' => $slug]);
    $hotels = array_map(fn (string $name) => Hotel::create([
        'hotel_group_id' => $account->id,
        'name' => "{$slug} {$name}",
        'slug' => "{$slug}-{$name}",
        'currency' => 'USD',
    ]), ['a', 'b']);

    return [$account, ...$hotels];
}

/**
 * A user whose default hotel is $default, assigned to any $others as well.
 *
 * @param  list<Hotel>  $others
 */
function spUser(Hotel $default, array $others = [], UserRole $role = UserRole::ADMIN, array $attributes = []): User
{
    $user = User::factory()->role($role)->create(['hotel_id' => $default->id, ...$attributes]);

    foreach ($others as $hotel) {
        $user->hotels()->attach($hotel->id, ['id' => (string) Str::uuid(), 'role' => $role->value, 'is_primary' => false]);
    }

    return $user;
}

/**
 * A request with a real token, as a client sends it: a fresh guard and user
 * each time, so nothing set on the user by an earlier request can carry over.
 *
 * @param  array<string, mixed>  $payload
 * @param  array<string, string>  $headers
 */
function spRequest($test, User $user, string $method, string $uri, array $payload = [], array $headers = []): TestResponse
{
    app('auth')->forgetGuards();

    return $test->json($method, $uri, $payload, [
        ...apiHeaders(),
        'Authorization' => 'Bearer '.$user->createToken('api')->plainTextToken,
        ...$headers,
    ]);
}

/*
| Impersonation sessions (spec 027), shared since spec 028 made them the only way
| into a hotel for a super admin.
*/

/**
 * Starts a session as $superAdmin for $target, through the real endpoint.
 *
 * @return array{token: string, token_id: int, expires_at: string}
 */
function impersonationSessionFor($test, User $superAdmin, User $target): array
{
    app('auth')->forgetGuards();

    return $test->withHeaders(apiHeaders())
        ->actingAs($superAdmin, 'sanctum')
        ->postJson("/api/superadmin/users/{$target->id}/impersonate")
        ->assertOk()
        ->json('body');
}

/*
 * Shared by the impersonation and activity log tests.
 */

function imLeaveSession(): void
{
    app('auth')->forgetGuards();
}

function imSuperAdmin(): User
{
    imLeaveSession();

    return User::factory()->role(UserRole::SUPER_ADMIN)->create();
}

/**
 * @param  array<string, mixed>  $payload
 * @param  array<string, string>  $headers
 */
function imRequest($test, string $token, string $method, string $uri, array $payload = [], array $headers = []): TestResponse
{
    app('auth')->forgetGuards();

    return $test->json($method, $uri, $payload, [...apiHeaders(), 'Authorization' => 'Bearer '.$token, ...$headers]);
}

/**
 * The plain-text token of a new session as $superAdmin for $target.
 */
function impersonationTokenFor($test, User $superAdmin, User $target): string
{
    return impersonationSessionFor($test, $superAdmin, $target)['token'];
}

/**
 * A super admin's own token on a hotel route (spec 028).
 */
function assertSuperAdminRefused(TestResponse $response): TestResponse
{
    return $response->assertForbidden()->assertJsonPath('body.reason', 'super_admin_token');
}

/*
|--------------------------------------------------------------------------
| Permission fixtures shared by the PermissionAuthorization*Test parts (spec 030)
|--------------------------------------------------------------------------
*/

function permissionApiHeaders(): array
{
    return ['X-API-KEY' => 'test-api-key'];
}

function hotelForPermissions(): Hotel
{
    $admin = User::factory()->role(UserRole::ADMIN)->create();
    $hotel = Hotel::create([
        'name' => 'Grand Harbor Hotel',
        'slug' => 'grand-harbor-'.$admin->id,
        'currency' => 'USD',
    ]);
    $admin->update(['hotel_id' => $hotel->id]);

    return $hotel;
}

/**
 * An employee of the hotel. With no permissions given they have no staff role
 * and so get the defaults; otherwise they hold a role granting exactly those.
 *
 * @param  list<Permission>|null  $permissions
 */
function employeeWithPermissions(Hotel $hotel, ?array $permissions = null): User
{
    $role = $permissions === null ? null : StaffRole::create([
        'hotel_id' => $hotel->id,
        'name' => 'Role '.uniqid(),
        'permissions' => array_map(fn (Permission $permission) => $permission->value, $permissions),
    ]);

    return User::factory()->role(UserRole::EMPLOYEE)->create([
        'hotel_id' => $hotel->id,
        'staff_role_id' => $role?->id,
    ]);
}

/**
 * Replace the AI prices the cost recorder uses, as config/ai-pricing.php
 * would declare them, in USD per million tokens:
 * ['openai:gpt-5.4' => ['input_tokens' => '1.00', 'output_tokens' => '10.00']].
 *
 * The pricing package reads its config once into singletons, so they are
 * forgotten here and rebuilt from the new prices on the next call.
 *
 * @param  array<string, array<string, string>>  $prices
 */
function priceAiModels(array $prices): void
{
    config(['ai-pricing.prices' => array_map(
        fn (array $rates) => array_map(fn (string $amount) => ['amount' => $amount, 'per' => '1000000'], $rates),
        $prices,
    )]);

    foreach ([ConfiguredPricingSource::class, CostResolver::class, ResponseCostResolver::class] as $abstract) {
        app()->forgetInstance($abstract);
    }

    AiPricing::clearResolvedInstance(ResponseCostResolver::class);
}

/*
| Hotel setup wizard (spec 033), shared by the HotelSetup*Test files.
*/

/**
 * A registered owner and their new hotel, through the real register endpoint,
 * so the hotel has its default teams and categories as a customer's would.
 *
 * @return array{0: User, 1: Hotel}
 */
function hsOwner(string $name = 'Setup Hotel'): array
{
    Notification::fake();

    $email = Str::slug($name).'-'.Str::random(6).'@example.com';

    test()->withHeaders(apiHeaders())->postJson('/api/register', [
        'name' => 'Owner of '.$name,
        'email' => $email,
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
        'hotel' => ['name' => $name, 'city' => 'Cairo'],
    ])->assertCreated();

    $owner = User::where('email', $email)->firstOrFail();

    return [$owner, Hotel::findOrFail($owner->hotel_id)];
}

/**
 * A setup endpoint call with a real token, working in $hotel when given.
 *
 * @param  array<string, mixed>  $payload
 */
function hsCall(User $user, string $method, string $uri, array $payload = [], ?Hotel $hotel = null): TestResponse
{
    return spRequest(test(), $user, $method, $uri, $payload, $hotel ? ['X-Hotel-Id' => $hotel->id] : []);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function hsApplyBody(string $preset = 'city_hotel', array $overrides = []): array
{
    return [
        'answers' => ['property_type' => 'hotel', 'size' => 'from_21_to_80', 'facilities' => []],
        'preset' => $preset,
        ...$overrides,
    ];
}

/**
 * The names of one kind of record in a hotel, sorted.
 *
 * @param  class-string  $model
 * @return list<string>
 */
function hsNames(string $model, Hotel $hotel): array
{
    return $model::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->orderBy('name')->pluck('name')->all();
}

/*
 * Billing fixtures (spec 034), shared by tests/Feature/Billing and the
 * margin and isolation tests.
 */

/** A published credit-rate set: the first one there, or a new one. */
function blRates(): CreditRateSet
{
    $catalogue = app(PlanCatalogue::class);

    return CreditRateSet::query()->whereNotNull('published_at')->first()
        ?? $catalogue->publishRateSet($catalogue->createRateSet(['ai_messages' => 1]));
}

/** A request client signed in as a new super admin. */
function blSuperAdmin()
{
    return test()->withHeaders(apiHeaders())->actingAs(User::factory()->role(UserRole::SUPER_ADMIN)->create(), 'sanctum');
}

/**
 * A published plan at one monthly price for the whole account (spec 045), with
 * optional hotel and per-hotel room limits (null = none).
 */
function blPlan(string $code, int $price = 100_000, int $credits = 1000, string $currency = 'EGP', ?int $maxHotels = null, ?int $maxRooms = null): PlanVersion
{
    $catalogue = app(PlanCatalogue::class);
    $rates = blRates();

    $plan = $catalogue->createPlan([
        'code' => $code,
        'name' => ucfirst($code),
        'currency' => $currency,
        'included_credits' => $credits,
        'credit_rate_set_id' => $rates->id,
        'price_minor' => $price,
        'max_hotels' => $maxHotels,
        'max_rooms_per_hotel' => $maxRooms,
    ]);

    return $catalogue->publishVersion($plan->versions()->first())->fresh();
}

/**
 * The Free plan (spec 044): published, marked as the fallback, charging
 * nothing, with the concierge only by default.
 *
 * @param  list<string>  $features
 */
function blFreePlan(int $credits = 100, ?int $maxHotels = 1, ?int $maxRooms = 30, array $features = ['concierge']): PlanVersion
{
    $catalogue = app(PlanCatalogue::class);
    $rates = blRates();

    $plan = $catalogue->createPlan([
        'code' => 'free',
        'name' => 'Free',
        'currency' => 'EGP',
        'included_credits' => $credits,
        'credit_rate_set_id' => $rates->id,
        'price_minor' => 0,
        'ai_features' => $features,
        'max_hotels' => $maxHotels,
        'max_rooms_per_hotel' => $maxRooms,
    ]);

    $version = $catalogue->publishVersion($plan->versions()->first());
    $catalogue->setFreeFallback($plan->refresh(), true);

    return $version->fresh();
}

/**
 * An account with one hotel per entry of $roomCounts, each with that many
 * rooms, and its owner.
 *
 * @return array{0: User, 1: HotelGroup, 2: list<Hotel>}
 */
function blAccount(array $roomCounts = [12]): array
{
    $hotels = [];

    foreach ($roomCounts as $i => $rooms) {
        $hotel = Hotel::create([
            'name' => 'Billing Hotel '.($i + 1),
            'slug' => 'billing-hotel-'.uniqid(),
            'currency' => 'EGP',
            'hotel_group_id' => $hotels[0]->hotel_group_id ?? null,
        ]);

        if ($rooms > 0) {
            avRooms($hotel, avType($hotel, 'Std'), $rooms);
        }

        $hotels[] = $hotel;
    }

    $owner = User::factory()->role(UserRole::ADMIN)->create([
        'hotel_id' => $hotels[0]->id,
        'hotel_group_id' => $hotels[0]->hotel_group_id,
        'group_role' => GroupRole::OWNER,
    ]);

    return [$owner, $hotels[0]->hotelGroup, $hotels];
}

/** Choose $version for the account and mark its first order paid now. */
function blActivate(HotelGroup $account, PlanVersion $version): Subscription
{
    $subscription = app(Subscriptions::class)->choose($account->subscription()->firstOrFail(), $version, null);
    blPay($subscription->pendingOrder, 'test-payment');

    return $subscription->fresh();
}

/** Record $order paid by hand, as a super admin would (method `other`, received now). */
function blPay(Order $order, string $reference): Order
{
    return app(SubscriptionPayments::class)->confirmPaid($order, $reference, PaymentDetails::manual(PaymentMethodKind::OTHER, now(), null));
}

/**
 * An order of the retired `hotel_added` kind (spec 045): nothing creates one any
 * more, but orders made before still fall overdue and can be paid or voided.
 */
function blLegacyHotelAddedOrder(Subscription $subscription): Order
{
    $net = 100_000;
    $vat = Money::vat($net, (string) config('billing.vat_rate'));

    $order = Order::create([
        'hotel_group_id' => $subscription->hotel_group_id,
        'subscription_id' => $subscription->id,
        'subscription_period_id' => $subscription->current_period_id,
        'kind' => OrderKind::HOTEL_ADDED,
        'service_from' => now(),
        'service_to' => $subscription->currentPeriod->ends_at,
        'currency' => $subscription->terms['currency'],
        'net_minor' => $net,
        'vat_rate' => (string) config('billing.vat_rate'),
        'vat_minor' => $vat,
        'total_minor' => $net + $vat,
        'idempotency_key' => 'legacy-hotel:'.Str::uuid7(),
        'due_at' => now()->addDays((int) config('billing.payment_window_days')),
    ]);

    $order->lines()->create([
        'plan_name' => $subscription->terms['plan_name'], 'plan_version' => $subscription->terms['plan_version'],
        'fee_minor' => $net, 'proration_numerator' => 1, 'proration_denominator' => 1, 'net_minor' => $net,
    ]);

    return $order;
}

/** A request to the hotel API as $user. */
function blCall(User $user, string $method, string $uri, array $payload = []): TestResponse
{
    return test()->withHeaders(apiHeaders())->actingAs($user, 'sanctum')->json($method, $uri, $payload);
}

/*
|--------------------------------------------------------------------------
| AI credit ledger fixtures (spec 035)
|--------------------------------------------------------------------------
*/

/** Publish a credit-rate set: what a trial account is debited at. */
function crRates(array $rates = ['ai_messages' => 1, 'recommendations_generated' => 2]): CreditRateSet
{
    $catalogue = app(PlanCatalogue::class);

    return $catalogue->publishRateSet($catalogue->createRateSet($rates));
}

/** Record one meter event for a hotel, as an AI call site does. */
function crMeter(Hotel $hotel, MeterFeature $feature, int $quantity = 1, ?string $key = null): ?MeterEvent
{
    return app(MeteringService::class)->recordForHotel($hotel, $feature, $quantity, idempotencyKey: $key);
}

/** The account's spendable credits. */
function crAvailable(HotelGroup $account): int
{
    return app(CreditBalances::class)->available($account->id);
}

/** Take every credit the account has, leaving it at exactly 0. */
function crDrain(HotelGroup $account): void
{
    $available = crAvailable($account);

    if ($available > 0) {
        app(CreditLedger::class)->adjust($account->id, -$available, 'test drain', knSuperAdmin());
    }
}

/*
|--------------------------------------------------------------------------
| Payment and billing-standing fixtures (spec 036)
|--------------------------------------------------------------------------
*/

/** An active account (first period paid) and its owner. */
function pyActive(array $roomCounts = [12]): array
{
    [$owner, $account, $hotels] = blAccount($roomCounts);
    blActivate($account, blPlan('starter-'.uniqid(), credits: 100));

    return [$owner, $account->fresh(), $hotels];
}

/** Travel to the end of the current period and renew: the renewal order, with its due date. */
function pyRenew(HotelGroup $account): Order
{
    $subscription = $account->subscription()->firstOrFail();
    test()->travelTo($subscription->currentPeriod->ends_at->copy()->addMinute());
    app(Subscriptions::class)->renew($subscription, now());

    return Order::query()->where('subscription_id', $subscription->id)->where('kind', OrderKind::PERIOD)->latest('created_at')->firstOrFail();
}

/** Run the billing-standing job once, now. */
function pyEnforce(): void
{
    (new EnforceBillingStandingJob)->handle(app(BillingStanding::class));
}

/** Use the fake payment provider. */
function pyFake(): void
{
    config(['billing.gateway.driver' => 'fake', 'billing.gateway.return_url' => 'https://app.test/billing']);
}

/** Post a signed fake-provider event to the webhook. */
function pyWebhook(GatewayEventType $type, array $fields = [], ?string $signature = null): TestResponse
{
    [$body, $headers] = FakeGateway::event($type, $fields);

    return test()->call('POST', '/api/billing/webhooks/fake', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_FAKE_SIGNATURE' => $signature ?? $headers[FakeGateway::SIGNATURE_HEADER],
    ], $body);
}

/** A fake success event paying $order in full, for $attempt if given. */
function pyPaidEvent(Order $order, ?PaymentAttempt $attempt = null, array $fields = []): TestResponse
{
    return pyWebhook(GatewayEventType::PAYMENT_SUCCEEDED, [
        'order_id' => $order->id,
        'attempt_id' => $attempt?->id,
        'amount_minor' => $order->total_minor,
        'currency' => $order->currency,
        'reference' => 'fake_pi_'.$order->id,
        ...$fields,
    ]);
}

/**
 * Move an account into grace: its renewal, unpaid past the payment window.
 * Grace is off by default (billing.grace_days = 0), so this turns it on.
 */
function pyGrace(HotelGroup $account, int $graceDays = 14): Order
{
    config(['billing.grace_days' => $graceDays]);
    $order = pyRenew($account);
    test()->travelTo($order->due_at->copy()->addMinute());
    pyEnforce();

    return $order;
}

/**
 * Move an account into billing suspension: its renewal, unpaid past the
 * payment window, and past its grace when grace is configured.
 */
function pySuspend(HotelGroup $account): Order
{
    $order = pyRenew($account);
    test()->travelTo($order->due_at->copy()->addMinute());
    pyEnforce();

    if ($graceEndsAt = $account->subscription()->first()->grace_ends_at) {
        test()->travelTo($graceEndsAt->copy()->addMinute());
        pyEnforce();
    }
    expect($account->subscription()->first()->state)->toBe(SubscriptionState::BILLING_SUSPENDED);

    return $order->fresh();
}

/*
|--------------------------------------------------------------------------
| Kashier payment sessions fixtures (spec 038)
|--------------------------------------------------------------------------
*/

/**
 * Use the Kashier driver in test mode, with Kashier faked over HTTP: a
 * session is created, and asking for its result finds none, unless $result
 * names a fixture. No request may leave the test.
 */
function ksKashier(?array $result = null): void
{
    config([
        'billing.gateway.driver' => 'kashier',
        'billing.gateway.return_url' => 'https://app.test/billing/return',
        'billing.gateway.kashier' => [
            'merchant_id' => 'MID-TEST-1',
            'secret_key' => 'ks-secret-value-123',
            'api_key' => 'ks-api-value-456',
            'mode' => 'test',
            'session_minutes' => 30,
            'allowed_methods' => 'card,wallet',
        ],
    ]);

    ksRespond('session', fn () => Http::response(ksFixture('create-session')));
    ksRespond('result', fn () => Http::response($result ?? ksFixture('session-payment-none')));

    Http::preventStrayRequests();
    Http::fake(fn (Illuminate\Http\Client\Request $request) => match (true) {
        str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/payment') => ksRespond('result')(),
        str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/v3/payment/sessions') => ksRespond('session')(),
        default => null,
    });
}

/**
 * What faked Kashier answers next: `session` (create a session) or `result`
 * (a session's result). Pass a closure returning an Http::response, or
 * throwing; call with one argument to read it.
 */
function ksRespond(string $call, ?Closure $answer = null): Closure
{
    static $answers = [];

    if ($answer !== null) {
        $answers[$call] = $answer;
    }

    return $answers[$call];
}

/** @return array<string, mixed> */
function ksFixture(string $name): array
{
    return json_decode(file_get_contents(base_path("tests/Fixtures/Kashier/{$name}.json")), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * Kashier's documented webhook signature, computed here on its own so a
 * mistake in the driver cannot pass by agreeing with itself.
 */
function ksSign(array $data, ?string $key = null): string
{
    $keys = $data['signatureKeys'];
    sort($keys);
    $pairs = array_map(fn (string $k) => $k.'='.rawurlencode(is_bool($data[$k]) ? ($data[$k] ? 'true' : 'false') : (string) $data[$k]), $keys);

    return hash_hmac('sha256', implode('&', $pairs), $key ?? (string) config('billing.gateway.kashier.api_key'));
}

/**
 * A Kashier webhook body for $attempt, paying $order's total unless $data
 * says otherwise.
 *
 * @return array<string, mixed>
 */
function ksEvent(PaymentAttempt $attempt, Order $order, string $fixture = 'webhook-pay-success', array $data = [], ?string $event = null): array
{
    $body = ksFixture($fixture);
    $body['data'] = [...$body['data'], 'merchantOrderId' => $attempt->id, 'amount' => KashierGateway::toDecimal((int) $order->total_minor, $order->currency), 'currency' => $order->currency, ...$data];
    $body['event'] = $event ?? $body['event'];

    return $body;
}

/** Post a Kashier webhook, signed correctly unless $signature is given. */
function ksWebhook(array $body, ?string $signature = null): TestResponse
{
    return test()->call('POST', '/api/billing/webhooks/kashier', [], [], [], array_filter([
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_KASHIER_SIGNATURE' => $signature ?? ksSign($body['data']),
    ], fn ($value) => $value !== ''), json_encode($body, JSON_THROW_ON_ERROR));
}

/** An active account's renewal, and the attempt its owner opened with Kashier. */
function ksCheckout(): array
{
    [$owner, $account] = pyActive();
    $order = pyRenew($account);
    $attempt = PaymentAttempt::findOrFail(blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->assertCreated()->json('body.attempt_id'));

    return [$owner, $account, $order, $attempt];
}

/*
|--------------------------------------------------------------------------
| Activity bookings of a reservation (SPEC 046)
|--------------------------------------------------------------------------
*/

/**
 * A reservation from today for four nights with `$rooms` rooms, and an
 * activity open every day for 10 people.
 *
 * @return array{0: Hotel, 1: Reservation, 2: Activity}
 */
function rbSetup(int $rooms = 1): array
{
    [$hotel, $type, $list] = fdHotel($rooms);
    $reservation = fdBook($hotel, $type, array_map(fn (Room $room) => $room->id, $list), [
        'departure_date' => now()->addDays(4)->toDateString(),
    ]);

    return [$hotel, $reservation, abActivity($hotel, ['name' => 'Snorkeling', 'daily_capacity' => 10])];
}

/**
 * A booking for two of the reservation's guest, `$days` from today.
 *
 * @param  array<string, mixed>  $attributes
 */
function rbBook(Reservation $reservation, Activity $activity, int $days, array $attributes = []): Booking
{
    return abBook($reservation->hotel, $activity, now()->addDays($days)->toDateString(), 2, [
        'guest_id' => $reservation->guest_id,
        'reservation_id' => $reservation->id,
        ...$attributes,
    ]);
}

/*
|--------------------------------------------------------------------------
| Sales (spec 049)
|--------------------------------------------------------------------------
*/

/**
 * A stay in one of the hotel's rooms from `$in` to `$out` (null: still there).
 */
function slStay(Hotel $hotel, RoomType $type, Room $room, string $in, ?string $out = null, array $guest = []): Stay
{
    $reservation = fdBook($hotel, $type, [null]);
    Guest::withoutGlobalScope('hotel')->whereKey($reservation->guest_id)->update($guest ?: ['first_name' => 'Sara', 'last_name' => 'Ali']);
    [$stay] = fdStays($reservation);
    $stay->forceFill([
        'room_id' => $room->id,
        'checked_in_at' => Carbon::parse($in),
        'checked_out_at' => $out ? Carbon::parse($out) : null,
        'status' => $out ? 'departed' : 'in_house',
    ])->saveQuietly();

    return $stay;
}

/**
 * Moves a stay the way RoomAssignmentService records it.
 */
function slMove(Stay $stay, Room $from, Room $to, string $at): void
{
    test()->travelTo(Carbon::parse($at));
    $stay->forceFill(['room_id' => $to->id])->saveQuietly();
    EventLogger::record($stay, 'room_moved', changes: ['from_room' => $from->room_number, 'to_room' => $to->room_number]);
    test()->travelBack();
}

/**
 * A booking that can be marked as paid.
 */
function slBooking(Hotel $hotel, array $attributes = []): Booking
{
    $status = $attributes['status'] ?? 'confirmed';
    unset($attributes['status']);
    $booking = wp5Booking($hotel, ['guest_id' => $attributes['guest_id'] ?? abGuest($hotel)->id, ...$attributes]);
    $booking->forceFill(['status' => $status])->saveQuietly();

    return $booking->fresh();
}

/**
 * @param  list<array<string, mixed>>  $rows  by column; the header is their keys
 */
function slCsv(array $rows): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'sales').'.csv';
    $out = fopen($path, 'w');
    fputcsv($out, array_keys($rows[0]), escape: '');
    foreach ($rows as $row) {
        fputcsv($out, $row, escape: '');
    }
    fclose($out);

    return new UploadedFile($path, 'sales.csv', 'text/csv', null, true);
}

/** One correct import row. */
function slRow(string $receipt, array $overrides = []): array
{
    return [
        'receipt_number' => $receipt,
        'item' => 'Lunch',
        'category' => 'food_drinks',
        'amount' => '12.50',
        'time' => '2026-09-10 13:00',
        'currency' => '',
        'room_number' => '',
        'booking_code' => '',
        ...$overrides,
    ];
}

/*
 * The AI's entries in the activity log (spec 050).
 */

function aiEntries(): Builder
{
    return EventLog::withoutGlobalScope('hotel')->whereNotNull('ai_category');
}

/**
 * @param  array<string, mixed>  $attributes
 */
function aiRunRow(string $hotelId, array $attributes = []): EventLog
{
    $entry = (new EventLog)->forceFill([
        'hotel_id' => $hotelId,
        'ai_category' => 'ai_run',
        'ai_agent' => 'concierge',
        'event_type' => 'run.completed',
        'actor_kind' => 'ai_agent',
        'result' => 'succeeded',
        'occurred_at' => now(),
        ...$attributes,
    ]);
    $entry->save();

    return $entry;
}

/**
 * Changes listed more than once: there must be none.
 *
 * @return list<string>
 */
function cmaRepeatedChanges(iterable $entries): array
{
    return collect($entries)->countBy(fn (EventLog $entry) => $entry->event_type.' '.$entry->subject_id)
        ->filter(fn (int $count) => $count > 1)->keys()->all();
}

/*
|--------------------------------------------------------------------------
| Languages (spec 053)
|--------------------------------------------------------------------------
*/

/** Sets the hotel's default language. */
function hotelSpeaks(Hotel $hotel, string $language): void
{
    $hotel->forceFill(['settings' => ['general' => ['language' => $language]]])->save();
}

/**
 * Every model the activity log records through RecordsEvents.
 *
 * @return list<class-string<Model>>
 */
function recordedModels(): array
{
    return collect(File::files(app_path('Models')))
        ->map(fn ($file) => 'App\\Models\\'.$file->getFilenameWithoutExtension())
        ->filter(fn (string $class) => class_exists($class) && in_array(RecordsEvents::class, class_uses_recursive($class), true))
        ->values()
        ->all();
}

function isArabic(?string $text): bool
{
    return preg_match('/\p{Arabic}/u', (string) $text) === 1;
}

/*
| Imports of rooms, activities and sales (spec 055).
*/

/** An .xlsx file of sheets by name, each a list of rows. A cell keeps its type. */
function iuBook(array $sheets, string $name = 'import.xlsx'): UploadedFile
{
    $book = new Spreadsheet;
    $book->removeSheetByIndex(0);
    foreach ($sheets as $title => $rows) {
        $sheet = $book->createSheet()->setTitle($title);
        foreach ($rows as $r => $row) {
            foreach (array_values($row) as $c => $value) {
                $sheet->getCell([$c + 1, $r + 1])->setValueExplicit($value, match (true) {
                    is_bool($value) => 'b',
                    is_int($value), is_float($value) => 'n',
                    default => 's',
                });
            }
        }
    }
    $path = tempnam(sys_get_temp_dir(), 'import').'.xlsx';
    IOFactory::createWriter($book, 'Xlsx')->save($path);

    return new UploadedFile($path, $name, null, null, true);
}

function iuUpload(User $user, string $kind, UploadedFile $file): TestResponse
{
    return test()->withHeaders(apiHeaders())->actingAs($user, 'sanctum')
        ->post('/api/imports', ['kind' => $kind, 'file' => $file], ['Accept' => 'application/json']);
}

/** The choices the screen suggests, with some of them changed. */
function iuOptions(array $screen, array $changes = []): array
{
    return [
        'sheet' => $screen['sheet'],
        'header_row' => $screen['header_row'],
        'columns' => array_column($screen['columns'], 'suggested_field', 'position'),
        'names' => $screen['names'],
        ...$changes,
    ];
}

/** Uploads a file and checks or imports it with the suggested columns. */
function iuRun(User $user, string $kind, UploadedFile $file, array $changes = [], string $action = 'import'): TestResponse
{
    $upload = iuUpload($user, $kind, $file)->assertCreated()->json('body');

    return fdPost(test(), $user, "/api/imports/{$upload['id']}/{$action}", iuOptions($upload['screen'], $changes));
}

/** The errors of a file that was not saved, as "row column". */
function iuErrors(TestResponse $response): array
{
    expect($response->json('body.status'))->not->toBe('imported');

    return array_map(fn (array $error) => trim("{$error['row']} {$error['column']}"), $response->json('body.result.errors') ?? []);
}
