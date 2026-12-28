<?php

use App\Enums\ActorKind;
use App\Enums\CreatedBy;
use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\EventLog;
use App\Models\Hotel;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\AiActivityRecorder;
use App\Support\Audit\EventLogger;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/*
 * Spec 050, story 1: an admin reads everything that happened in the hotel.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

/**
 * A row written straight into the log, for shapes no current writer produces.
 *
 * @param  array<string, mixed>  $attributes
 */
function elcRow(Hotel $hotel, array $attributes = []): EventLog
{
    return EventLog::create([
        'hotel_id' => $hotel->id,
        'event_type' => 'task.updated',
        'subject_type' => (new Task)->getMorphClass(),
        'subject_id' => (string) Str::uuid7(),
        'actor_kind' => ActorKind::SYSTEM->value,
        'occurred_at' => now(),
        ...$attributes,
    ]);
}

function elcList($test, User $user, string $query = ''): array
{
    return cmaRequest($test, $user, 'GET', '/api/event-log'.$query)->assertOk()->json('body.data');
}

it('lists staff, AI and system entries newest first', function () {
    $hotel = cmaHotel();
    $admin = cmaAdmin($hotel);

    $this->travelTo(now()->subMinutes(3));
    $guest = gsGuest($hotel);
    $this->travelTo(now()->addMinute());
    EventLogger::asAiAgent(fn () => $guest->update(['is_vip' => true]), onBehalfOf: $admin, ai: ['agent' => 'admin_advisor', 'tool' => 'UpdateGuestTool']);
    $this->travelTo(now()->addMinute());
    $this->actingAs($admin);
    $guest->update(['first_name' => 'Nour']);
    $this->travelBack();

    $entries = collect(elcList($this, $admin))->where('subject.id', $guest->id)->values();

    expect($entries->pluck('actor_kind')->all())->toBe(['user', 'ai_agent', 'system'])
        ->and($entries[0]['subject'])->toBe(['type' => 'guest', 'id' => $guest->id, 'name' => 'Nour Haddad', 'history_url' => "/api/history/guest/{$guest->id}"])
        ->and($entries[0]['actor'])->toBe(['type' => 'user', 'id' => $admin->id, 'name' => $admin->name])
        ->and($entries[0]['changes']['first_name'])->toBe(['to' => 'Nour', 'from' => 'Lina'])
        ->and($entries[0]['ai'])->toBeNull()
        ->and($entries[0]['result'])->toBe('succeeded')
        ->and($entries[0]['account_wide'])->toBeFalse()
        ->and($entries[1]['ai'])->toMatchArray(['category' => 'data_change', 'agent' => 'admin_advisor', 'tool' => 'UpdateGuestTool', 'usage' => null])
        ->and($entries[2]['actor'])->toBeNull();
});

it('pages entries of one instant without skipping or repeating any', function () {
    $hotel = cmaHotel();
    $admin = cmaAdmin($hotel);
    $at = now()->addDay();
    $ids = collect(range(1, 7))->map(fn () => elcRow($hotel, ['occurred_at' => $at])->id);

    $seen = collect(range(1, 3))->flatMap(fn (int $page) => array_column(elcList($this, $admin, "?per_page=3&page={$page}"), 'id'));

    expect($seen->take(7)->values()->all())->toBe($ids->reverse()->values()->all());
});

it('pages 25 by default and refuses more than 100', function () {
    $hotel = cmaHotel();
    $admin = cmaAdmin($hotel);
    foreach (range(1, 30) as $i) {
        elcRow($hotel);
    }

    expect(elcList($this, $admin))->toHaveCount(25);
    cmaRequest($this, $admin, 'GET', '/api/event-log?per_page=101')->assertStatus(422)->assertJsonValidationErrors('per_page');
});

it('keeps the names of a deleted record and a deleted person', function () {
    $hotel = cmaHotel();
    $admin = cmaAdmin($hotel);
    $other = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $hotel->id]);
    $this->actingAs($other);
    $guest = gsGuest($hotel);
    $guest->delete();
    $name = $other->name;
    $other->delete();

    $entry = collect(elcList($this, $admin))->firstWhere('event_type', 'guest.deleted');

    expect($entry['subject']['name'])->toBe('Lina Haddad')
        ->and($entry['actor']['name'])->toBe($name)
        ->and($entry['context'])->not->toHaveKey('ip');
});

it('names the super admin of a session, without their contact details or ip', function () {
    $hotel = cmaHotel();
    $admin = cmaAdmin($hotel);
    $super = imSuperAdmin();
    $token = impersonationTokenFor($this, $super, $admin);

    imRequest($this, $token, 'POST', '/api/guest', ['hotel_id' => $hotel->id, 'first_name' => 'Sara', 'external_id' => 'x-1', 'channel' => 'booking_com'])->assertSuccessful();
    $entry = collect(imRequest($this, $token, 'GET', '/api/event-log')->assertOk()->json('body.data'))->firstWhere('event_type', 'guest.created');

    expect($entry['actor'])->toBe(['type' => 'user', 'id' => $super->id, 'name' => $super->name])
        ->and($entry['impersonated_user_id'])->toBe($admin->id)
        ->and($entry['context'])->not->toHaveKey('ip')
        ->and(json_encode($entry))->not->toContain($super->email);
});

it('hides text the AI wrote, whoever makes the entry', function () {
    $hotel = cmaHotel();
    $admin = cmaAdmin($hotel);
    $task = Task::create(['hotel_id' => $hotel->id, 'title' => 'SECRET leak report', 'status' => 'pending', 'created_by' => CreatedBy::AI]);
    $this->actingAs($admin);
    $task->update(['title' => 'Fix sink', 'priority' => 'high']);

    $body = cmaRequest($this, $admin, 'GET', '/api/event-log')->assertOk()->getContent();
    $entry = collect(elcList($this, $admin))->firstWhere('event_type', 'task.updated');

    expect($body)->not->toContain('SECRET')
        ->and($entry['hidden_fields'])->toBe(['title'])
        ->and($entry['changes'])->toHaveKey('priority')
        ->and($entry['changes'])->not->toHaveKey('title')
        ->and($entry['subject']['name'])->toBeNull()
        ->and($entry['context'] ?? [])->not->toHaveKey('hidden_fields');
});

it('hides the text of task entries written before names were stored', function () {
    $hotel = cmaHotel();
    elcRow($hotel, ['changes' => ['title' => ['to' => 'SECRET'], 'status' => ['to' => 'pending']]]);

    $entry = elcList($this, cmaAdmin($hotel))[0];

    expect($entry['hidden_fields'])->toBe(['title'])->and($entry['changes'])->toBe(['status' => ['to' => 'pending']]);
});

it('hides the words of a guest recorded on an event', function () {
    $hotel = cmaHotel();
    elcRow($hotel, ['event_type' => 'task.room_change_requested', 'subject_name' => 'Room change', 'changes' => ['reason' => 'SECRET', 'preference' => 'SECRET too']]);

    $entry = elcList($this, cmaAdmin($hotel))[0];

    expect($entry['changes'])->toBeNull()->and($entry['hidden_fields'])->toBe(['reason', 'preference']);
});

it('returns plain values and lists in changes as they are', function () {
    $hotel = cmaHotel();
    elcRow($hotel, ['event_type' => 'reservation.no_show_marked', 'changes' => ['stays' => ['a', 'b'], 'task_id' => 'c']]);

    expect(elcList($this, cmaAdmin($hotel))[0]['changes'])->toEqual(['stays' => ['a', 'b'], 'task_id' => 'c']);
});

it('has no write routes', function () {
    $hotel = cmaHotel();
    $admin = cmaAdmin($hotel);

    foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
        cmaRequest($this, $admin, $method, '/api/event-log')->assertStatus(405);
    }
});

it('hides a booking\'s cancellation reason, which can be a guest\'s words', function () {
    $hotel = cmaHotel();
    elcRow($hotel, ['event_type' => 'booking.cancelled', 'subject_type' => (new Booking)->getMorphClass(), 'changes' => ['cancellation_reason' => ['to' => 'SECRET']]]);

    expect(elcList($this, cmaAdmin($hotel))[0]['hidden_fields'])->toBe(['cancellation_reason']);
});

it('keeps a super admin\'s address off an AI entry about a guest', function () {
    $hotel = cmaHotel();
    $admin = cmaAdmin($hotel);
    $guest = gsGuest($hotel);
    $token = PersonalAccessToken::findToken(impersonationTokenFor($this, imSuperAdmin(), $admin));
    app('auth')->forgetGuards();
    Auth::setUser($admin->withAccessToken($token));
    $this->app->instance('request', Request::create('/x', server: ['REMOTE_ADDR' => '203.0.113.7']));
    (new ReflectionProperty(Application::class, 'isRunningInConsole'))->setValue($this->app, false);

    $entry = AiActivityRecorder::outreach('proactive.sent', $guest, $guest, 'SendProactiveMessageJob');

    expect($entry->context)->not->toHaveKey('ip')
        ->and($entry->context['impersonated_user_id'])->toBe($admin->id);
});

it('holds no platform event about the hotel or its account (spec 054)', function () {
    $hotel = cmaHotel();
    EventLogger::recordPlatform('platform.hotel.updated', $hotel);
    EventLogger::recordPlatform('platform.account.updated', $hotel->hotelGroup);

    $types = array_column(cmaRequest($this, cmaAdmin($hotel), 'GET', '/api/event-log?per_page=100')->assertOk()->json('body.data'), 'event_type');

    expect(preg_grep('/^(platform|billing)\./', $types))->toBe([]);
});
