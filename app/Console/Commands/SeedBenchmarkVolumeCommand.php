<?php

namespace App\Console\Commands;

use App\Enums\GroupRole;
use App\Enums\ReservationRoomStatus;
use App\Enums\ReservationStatus;
use App\Enums\StayStatus;
use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\User;
use App\Support\Knowledge\ChunkSynchronizer;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Builds the data volume the performance targets are measured at (spec 017
 * SC-005, research R7): by default 100 hotels, each with three years of
 * reservations (about 15,000), their room lines and stays, activity
 * bookings and 200 knowledge passages.
 *
 * Writes in bulk, bypassing model events: this is measurement data, not
 * business data. It refuses any database whose name does not end in _bench,
 * so it can never touch the development or test database.
 */
class SeedBenchmarkVolumeCommand extends Command
{
    protected $signature = 'hardening:seed-volume
        {--hotels=100 : How many hotels to create}
        {--years=3 : How many years of reservations each hotel gets}
        {--rooms=60 : Rooms per hotel}
        {--events=0 : Seed one hotel with this many activity log rows instead (spec 050 SC-004)}
        {--platform-events=0 : With --events, add this many platform rows across 500 accounts (spec 054 SC-004)}';

    protected $description = 'Seed the SC-005 benchmark volume into a *_bench database';

    private const BATCH = 1000;

    private const ROOM_TYPES = 4;

    private const ACTIVITIES = 5;

    private const KNOWLEDGE_PASSAGES = 200;

    private int $bookingNumber = 0;

    public function handle(): int
    {
        $database = (string) DB::connection()->getDatabaseName();

        if (! str_ends_with($database, '_bench')) {
            $this->error("Refusing to seed \"{$database}\": the database name must end in _bench.");

            return self::FAILURE;
        }

        if (($events = (int) $this->option('events')) > 0) {
            $this->seedActivityLog($events);
            $this->seedPlatformLog((int) $this->option('platform-events'));
            DB::statement('ANALYZE event_log');

            return self::SUCCESS;
        }

        $hotels = (int) $this->option('hotels');
        $years = (int) $this->option('years');
        $rooms = (int) $this->option('rooms');

        $bar = $this->output->createProgressBar($hotels);
        // Continue after any earlier run instead of reusing its references.
        $this->bookingNumber = (int) DB::table('bookings')->count();

        foreach (range(1, $hotels) as $number) {
            DB::transaction(fn () => $this->seedHotel($number, $years, $rooms));
            $bar->advance();
        }

        $bar->finish();
        $this->newLine();
        $this->info('Reservations: '.DB::table('reservations')->count().', bookings: '.DB::table('bookings')->count().', passages: '.DB::table('knowledge_chunks')->count());

        return self::SUCCESS;
    }

    /**
     * One hotel whose activity log holds `$events` rows over a year, written
     * by one statement: a third by the AI, 40 staff, and a single row that is
     * the only one with its action, tool and result.
     */
    private function seedActivityLog(int $events): void
    {
        $suffix = Str::lower(Str::random(6));
        $hotel = Hotel::create(['name' => "Log bench {$suffix}", 'slug' => "log-bench-{$suffix}", 'currency' => 'USD']);
        $admin = User::create([
            'name' => 'Bench Admin', 'email' => "bench-{$suffix}@example.test", 'password' => Str::random(32),
            'role' => UserRole::ADMIN, 'hotel_id' => $hotel->id,
        ]);

        DB::statement(<<<'SQL'
            INSERT INTO event_log (
                id, hotel_id, event_type, subject_type, subject_id, subject_name, actor_type, actor_id, actor_name, actor_kind,
                result, ai_category, ai_agent, ai_tool, ai_run_id, conversation_id, evidence_level, occurred_at
            )
            SELECT
                gen_random_uuid(), ?::uuid,
                (ARRAY['reservation.updated','booking.created','guest.updated','task.created','stay.checked_in','room.updated','user.signed_in','sale.created'])[1 + n % 8],
                (ARRAY['App\Models\Reservation','App\Models\Booking','App\Models\Guest','App\Models\Task','App\Models\Stay','App\Models\Room','App\Models\User','App\Models\Sale'])[1 + n % 8],
                md5('record' || (n % 50000))::uuid, 'Record ' || (n % 50000),
                'App\Models\User', md5('staff' || (n % 40))::uuid, 'Staff ' || (n % 40),
                CASE WHEN n % 3 = 0 THEN 'ai_agent' ELSE 'user' END,
                'succeeded',
                CASE WHEN n % 3 = 0 THEN 'data_change' END,
                CASE WHEN n % 3 = 0 THEN (ARRAY['concierge','admin_advisor','insights'])[1 + n % 3] END,
                CASE WHEN n % 3 = 0 THEN 'Tool' || (n % 30) END,
                CASE WHEN n % 3 = 0 THEN md5('run' || (n / 5))::uuid END,
                CASE WHEN n % 3 = 0 THEN 'conv-' || (n % 5000) END,
                'L1', NOW() - (n * INTERVAL '31 seconds')
            FROM generate_series(1, ?) AS n
        SQL, [$hotel->id, $events]);

        // The row only one filter value matches, the oldest in the log.
        DB::table('event_log')->insert([
            'id' => (string) Str::uuid7(), 'hotel_id' => $hotel->id, 'event_type' => 'refused', 'actor_kind' => 'import', 'result' => 'failed',
            'ai_category' => 'guest_outreach', 'ai_agent' => 'knowledge', 'ai_tool' => 'RareTool', 'conversation_id' => 'conv-rare',
            'ai_run_id' => (string) Str::uuid7(), 'occurred_at' => now()->subYears(3),
        ]);

        $this->info("Hotel {$hotel->id}, admin {$admin->id}, rows: ".DB::table('event_log')->where('hotel_id', $hotel->id)->count());
    }

    /** The platform's own rows over a year: a third by the system, the rest by 5 super admins. */
    private function seedPlatformLog(int $events): void
    {
        DB::statement(<<<'SQL'
            INSERT INTO event_log (
                id, is_platform, hotel_group_id, event_type, subject_type, subject_id, subject_name,
                actor_type, actor_id, actor_name, actor_kind, result, evidence_level, occurred_at
            )
            SELECT
                gen_random_uuid(), true, md5('account' || (n % 500))::uuid,
                (ARRAY['platform.account.updated','platform.hotel.updated','platform.user.updated','billing.renewed','billing.order_paid','user.signed_in'])[1 + n % 6],
                (ARRAY['App\Models\HotelGroup','App\Models\Hotel','App\Models\User','App\Models\Subscription','App\Models\Order','App\Models\User'])[1 + n % 6],
                md5('platform' || (n % 2000))::uuid, 'Record ' || (n % 2000),
                CASE WHEN n % 3 > 0 THEN 'App\Models\User' END,
                CASE WHEN n % 3 > 0 THEN md5('super' || (n % 5))::uuid END,
                CASE WHEN n % 3 > 0 THEN 'Super ' || (n % 5) END,
                CASE WHEN n % 3 > 0 THEN 'user' ELSE 'system' END,
                CASE WHEN n % 1000 = 0 THEN 'failed' ELSE 'succeeded' END,
                'L1', NOW() - (n * INTERVAL '10 minutes')
            FROM generate_series(1, ?) AS n
        SQL, [$events]);
    }

    private function seedHotel(int $number, int $years, int $roomCount): void
    {
        $owner = User::factory()->role(UserRole::ADMIN)->create(['email' => "bench-owner-{$number}-".Str::random(6).'@example.test']);
        $hotel = Hotel::create([
            'name' => "Bench Hotel {$number}",
            'slug' => "bench-hotel-{$number}-".Str::random(6),
            'currency' => 'USD',
        ]);
        // The account owner, as registration makes one.
        $owner->update(['hotel_id' => $hotel->id, 'hotel_group_id' => $hotel->hotel_group_id, 'group_role' => GroupRole::OWNER]);
        $now = now();

        $types = [];
        foreach (range(1, self::ROOM_TYPES) as $t) {
            $types[] = $this->insert('room_types', [
                'hotel_id' => $hotel->id, 'name' => "Type {$t}", 'max_occupancy' => 3, 'adult_capacity' => 2,
                'child_capacity' => 1, 'base_price' => 100 * $t, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $rooms = [];
        foreach (range(1, $roomCount) as $r) {
            $rooms[] = ['id' => $this->insert('rooms', [
                'hotel_id' => $hotel->id, 'room_type_id' => $types[$r % self::ROOM_TYPES], 'room_number' => (string) (100 + $r),
                'status' => 'available', 'housekeeping_status' => 'clean', 'created_at' => $now, 'updated_at' => $now,
            ]), 'type' => $types[$r % self::ROOM_TYPES]];
        }

        $activities = [];
        foreach (range(1, self::ACTIVITIES) as $a) {
            $activities[] = $this->insert('activities', [
                'hotel_id' => $hotel->id, 'name' => "Activity {$a}", 'price' => 50, 'currency' => 'USD',
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $guests = [];
        foreach (range(1, 4000) as $g) {
            $guests[] = ['id' => (string) Str::uuid(), 'hotel_id' => $hotel->id, 'first_name' => "Guest{$g}", 'last_name' => 'Bench',
                'phone_number' => '+2010'.str_pad((string) ($number * 10000 + $g), 8, '0', STR_PAD_LEFT),
                'created_at' => $now, 'updated_at' => $now];
        }
        $this->bulk('guests', $guests);

        $this->seedReservations($hotel, $rooms, $guests, $activities, $years);
        $this->seedKnowledge($hotel);
    }

    /**
     * Each room gets back-to-back stays from $years ago to 90 days ahead, so
     * no two live lines ever hold one room on the same night.
     */
    private function seedReservations(Hotel $hotel, array $rooms, array $guests, array $activities, int $years): void
    {
        $today = CarbonImmutable::now()->startOfDay();
        $end = $today->addDays(90);
        $reservations = $lines = $stays = $bookings = [];
        $sequence = 0;

        foreach ($rooms as $room) {
            $start = $today->subYears($years)->addDays(random_int(0, 3));

            while ($start < $end) {
                $nights = random_int(1, 5);
                $departure = $start->addDays($nights);
                $cancelled = random_int(1, 10) === 1;
                $guest = $guests[array_rand($guests)]['id'];
                $reservationId = (string) Str::uuid();
                $lineId = (string) Str::uuid();
                $sequence++;

                [$reservationStatus, $stayStatus] = match (true) {
                    $cancelled => [ReservationStatus::CANCELLED, StayStatus::CANCELLED],
                    $departure <= $today => [ReservationStatus::CHECKED_OUT, StayStatus::DEPARTED],
                    $start <= $today => [ReservationStatus::CHECKED_IN, StayStatus::IN_HOUSE],
                    default => [ReservationStatus::CONFIRMED, StayStatus::EXPECTED],
                };

                $reservations[] = [
                    'id' => $reservationId, 'hotel_id' => $hotel->id, 'guest_id' => $guest,
                    'reservation_id' => 'BENCH-'.$sequence, 'arrival_date' => $start->toDateString(),
                    'departure_date' => $departure->toDateString(), 'status' => $reservationStatus->value,
                    'adults' => 2, 'children' => 0, 'reservation_value' => 100 * $nights, 'currency' => 'USD',
                    'created_at' => $start->subDays(20), 'updated_at' => $start,
                ];
                $lines[] = [
                    'id' => $lineId, 'hotel_id' => $hotel->id, 'reservation_id' => $reservationId,
                    'room_type_id' => $room['type'], 'room_id' => $cancelled ? null : $room['id'],
                    'status' => $cancelled ? ReservationRoomStatus::CANCELLED->value : ReservationRoomStatus::RESERVED->value,
                    'created_at' => $start->subDays(20), 'updated_at' => $start,
                ];
                $stays[] = [
                    'id' => (string) Str::uuid(), 'hotel_id' => $hotel->id, 'guest_id' => $guest,
                    'reservation_id' => $reservationId, 'reservation_room_id' => $lineId,
                    'room_id' => $cancelled ? null : $room['id'], 'status' => $stayStatus->value,
                    'planned_arrival_date' => $start->toDateString(), 'planned_departure_date' => $departure->toDateString(),
                    'nights' => $nights, 'adults' => 2, 'children' => 0, 'created_at' => $start->subDays(20), 'updated_at' => $start,
                ];

                if (! $cancelled && random_int(1, 3) === 1) {
                    $bookings[] = [
                        'id' => (string) Str::uuid(), 'hotel_id' => $hotel->id, 'guest_id' => $guest,
                        'reservation_id' => $reservationId, 'activity_id' => $activities[array_rand($activities)],
                        // Sequential, so 600,000 references never collide (8 characters max).
                        'reference' => 'R'.str_pad(strtoupper(base_convert((string) ++$this->bookingNumber, 10, 36)), 7, '0', STR_PAD_LEFT), 'item_name' => 'Activity',
                        'status' => $departure <= $today ? 'realised' : 'confirmed', 'pax' => 2,
                        'scheduled_date' => $start->toDateString(), 'charge_model' => 'pay_on_site',
                        'expected_value' => 100, 'currency' => 'USD', 'origin' => 'staff',
                        'created_at' => $start->subDays(5), 'updated_at' => $start,
                    ];
                }

                $start = $departure->addDays(random_int(0, 3));
            }
        }

        $this->bulk('reservations', $reservations);
        $this->bulk('reservation_rooms', $lines);
        $this->bulk('stays', $stays);
        $this->bulk('bookings', $bookings);
    }

    /**
     * Passages with random stored embeddings: enough for the vector index to
     * be measured, without any provider call.
     */
    private function seedKnowledge(Hotel $hotel): void
    {
        $now = now();
        $rows = [];

        foreach (range(1, self::KNOWLEDGE_PASSAGES) as $k) {
            $vector = array_map(fn () => mt_rand() / mt_getrandmax() - 0.5, range(1, ChunkSynchronizer::DIMENSIONS));
            $rows[] = [
                'id' => (string) Str::uuid(), 'hotel_id' => $hotel->id, 'chunkable_type' => 'knowledge_base_article',
                'chunkable_id' => (string) Str::uuid(), 'category' => 'policy', 'content' => "Bench passage {$k}",
                'embedding' => '['.implode(',', $vector).']', 'created_at' => $now, 'updated_at' => $now,
            ];
        }

        $this->bulk('knowledge_chunks', $rows, 200);
    }

    private function insert(string $table, array $row): string
    {
        $row['id'] = (string) Str::uuid();
        DB::table($table)->insert($row);

        return $row['id'];
    }

    private function bulk(string $table, array $rows, int $size = self::BATCH): void
    {
        foreach (array_chunk($rows, $size) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }
}
