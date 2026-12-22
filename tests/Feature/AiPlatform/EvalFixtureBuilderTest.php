<?php

use App\Evals\Cases\EvalCase;
use App\Evals\Fixtures\FixtureBuilder;
use App\Models\Activity;
use App\Models\Booking;
use App\Models\Guest;
use App\Models\GuestMemory;
use App\Models\Hotel;
use App\Models\KnowledgeBaseArticle;
use App\Models\KnowledgeChunk;
use App\Models\Recommendation;
use App\Models\Reservation;
use App\Models\Task;
use App\Models\User;
use App\Services\Billing\CreditBalances;
use App\Support\Settings\HotelSettings;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
| Spec 040, FR-004 and quickstart Q14: every case gets its own account and
| hotel, built from what it declares, on the case clock.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Queue::fake();
    knFakeEmbeddings();
});

/**
 * @param  array<string, mixed>  $fixture
 */
function efbCase(array $fixture, string $agent = 'concierge', array $actor = ['guest' => 'lina']): EvalCase
{
    return new EvalCase(
        id: 'fixture-case',
        agent: $agent,
        title: 'Fixture',
        protects: 'FR-004',
        tags: [],
        at: CarbonImmutable::parse('2027-03-10 10:00', 'Africa/Cairo'),
        actor: $actor,
        fixture: $fixture,
        history: [],
        turns: [['message' => 'Hi']],
        checks: [],
        rubric: [],
        allowPhrases: [],
        repeat: 1,
        threshold: 1.0,
        version: 'sha256:test',
        file: 'fixture-case.yaml',
    );
}

function efbFullFixture(): array
{
    return [
        'hotels' => [
            'main' => ['name' => 'Palm Bay Resort', 'timezone' => 'Africa/Cairo'],
            'second' => ['name' => 'Desert Camp', 'timezone' => 'Africa/Cairo'],
        ],
        'admins' => ['sara' => ['hotel' => 'main', 'name' => 'Sara Admin', 'owner' => true]],
        'room_types' => ['deluxe' => ['hotel' => 'main', 'name' => 'Deluxe', 'price' => 120]],
        'rooms' => ['r214' => ['type' => 'deluxe', 'number' => '214']],
        'guests' => [
            'lina' => ['first_name' => 'Lina', 'last_name' => 'Haddad', 'phone' => '+20 100 0000001', 'vip' => true],
        ],
        'reservations' => [
            'stay' => ['guest' => 'lina', 'room_type' => 'deluxe', 'rooms' => ['r214'], 'arrival' => '-1d', 'departure' => '+3d', 'checked_in' => true, 'code' => 'R-100'],
        ],
        'activities' => [
            'snorkel' => ['name' => 'Reef Snorkelling', 'price' => 40, 'capacity' => 10],
            'cruise' => ['name' => 'Sunset Cruise', 'capacity' => 4, 'full_on' => '+1d'],
        ],
        'bookings' => ['b1' => ['guest' => 'lina', 'activity' => 'snorkel', 'at' => '+1d 09:00']],
        'requests' => ['ac' => ['guest' => 'lina', 'title' => 'Air conditioner broken', 'signal' => 'maintenance_request']],
        'knowledge' => [
            'pool' => ['title' => 'Pool Hours', 'content' => 'The pool is open from 8:00 to 20:00.', 'updated' => '-10d'],
            'shared' => ['scope' => 'general', 'title' => 'Late checkout practice', 'content' => 'Late checkout is usually on request.'],
        ],
        'memories' => ['m1' => ['guest' => 'lina', 'category' => 'preference', 'content' => 'Prefers a quiet room.']],
        'recommendations' => ['rec' => ['reservation' => 'stay', 'activity' => 'snorkel', 'reason' => 'Loves the sea']],
    ];
}

it('builds every fixture section in one account, on the case clock', function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-10 08:00', 'UTC'));
    $refs = app(FixtureBuilder::class)->build(efbCase(efbFullFixture()));

    $main = $refs->hotel('main');
    $second = $refs->hotel('second');

    expect($second->hotel_group_id)->toBe($main->hotel_group_id)
        ->and($main->timezone)->toBe('Africa/Cairo');

    $admin = User::find($refs->id('sara'));
    expect($admin->hotel_id)->toBe($main->id)
        ->and($admin->isOwner())->toBeTrue();

    TenantContext::runForHotel($main->id, function () use ($refs) {
        $reservation = Reservation::find($refs->id('stay'));

        expect($reservation->reservation_id)->toBe('R-100')
            ->and($reservation->arrival_date->toDateString())->toBe('2027-03-09')
            ->and($reservation->departure_date->toDateString())->toBe('2027-03-13')
            ->and($reservation->status->value)->toBe('checked_in')
            ->and(Guest::find($refs->id('lina'))->is_vip)->toBeTrue()
            ->and(Booking::where('activity_id', $refs->id('snorkel'))->count())->toBe(1)
            ->and(Booking::where('activity_id', $refs->id('cruise'))->sum('pax'))->toBe(4)
            ->and(Task::find($refs->id('ac'))->guest_signal->value)->toBe('maintenance_request')
            ->and(GuestMemory::where('guest_id', $refs->id('lina'))->count())->toBe(1)
            ->and(Recommendation::find($refs->id('rec'))->status->value)->toBe('approved');
    });

    $pool = KnowledgeBaseArticle::withoutGlobalScope('hotel')->find($refs->id('pool'));
    $shared = KnowledgeBaseArticle::withoutGlobalScope('hotel')->find($refs->id('shared'));

    expect($pool->hotel_id)->toBe($main->id)
        ->and($pool->updated_at->toDateString())->toBe('2027-02-28')
        ->and($shared->hotel_id)->toBeNull()
        ->and(KnowledgeChunk::withoutGlobalScope('hotel')->where('chunkable_id', $pool->id)->exists())->toBeTrue();
});

it('grants the fixture account its credits', function () {
    $refs = app(FixtureBuilder::class)->build(efbCase(['guests' => ['lina' => []]]));

    expect(app(CreditBalances::class)->available($refs->hotel('main')->hotel_group_id))
        ->toBeGreaterThanOrEqual(FixtureBuilder::DEFAULT_CREDITS);
});

it('builds an implicit hotel named main when the case has none', function () {
    $refs = app(FixtureBuilder::class)->build(efbCase(['guests' => ['lina' => []]]));

    expect($refs->hotel('main'))->toBeInstanceOf(Hotel::class)
        ->and(Guest::withoutGlobalScope('hotel')->find($refs->id('lina'))->hotel_id)->toBe($refs->id('main'));
});

it('leaves nothing of one case for the next when the case is rolled back', function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-10 08:00', 'UTC'));
    $hotels = Hotel::count();

    DB::beginTransaction();
    app(FixtureBuilder::class)->build(efbCase(efbFullFixture()));
    DB::rollBack();

    expect(Hotel::count())->toBe($hotels)
        ->and(Activity::withoutGlobalScope('hotel')->where('name', 'Reef Snorkelling')->exists())->toBeFalse()
        ->and(KnowledgeBaseArticle::withoutGlobalScope('hotel')->where('title', 'Pool Hours')->exists())->toBeFalse();
});

it('gives a hotel the settings its case declares, and a guest no address when it says so (spec 048)', function () {
    $refs = app(FixtureBuilder::class)->build(efbCase([
        'hotels' => ['main' => ['settings' => ['bookings' => ['confirmation_mode' => 'staff_approval']]]],
        'guests' => ['lina' => ['email' => false]],
    ]));

    expect(HotelSettings::for(Hotel::sole())->get('bookings.confirmation_mode'))->toBe('staff_approval')
        ->and(Guest::withoutGlobalScope('hotel')->sole()->email)->toBeNull();
});
