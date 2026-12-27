<?php

use App\Enums\ActorKind;
use App\Models\Booking;
use App\Models\EventLog;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| Spec 053, FR-017: the activity log and a record's history read in the reader's
| language, worked out when they are read, so old entries are covered too.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

/**
 * An admin whose hotel's log holds only the given entry.
 *
 * @param  array<string, mixed>  $attributes
 * @return array{0: User, 1: EventLog}
 */
function ellEntry(array $attributes): array
{
    $hotel = cmaHotel();
    $admin = cmaAdmin($hotel);
    EventLog::withoutGlobalScope('hotel')->getQuery()->where('hotel_id', $hotel->id)->delete();

    return [$admin, EventLog::create([
        'hotel_id' => $hotel->id,
        'subject_type' => (new Reservation)->getMorphClass(),
        'subject_id' => (string) Str::uuid7(),
        'actor_kind' => ActorKind::SYSTEM->value,
        'occurred_at' => now(),
        ...$attributes,
    ])];
}

/** @return array<string, mixed> the labels of the log's only entry */
function ellLabels($test, User $admin, string $locale = 'ar'): array
{
    return cmaRequest($test->withHeaders(['X-Locale' => $locale]), $admin, 'GET', '/api/event-log')
        ->assertOk()->assertJsonCount(1, 'body.data')->json('body.data.0.labels');
}

it('reads one stored entry in each reader\'s language, without changing it', function () {
    [$admin, $entry] = ellEntry([
        'event_type' => 'reservation.updated',
        'changes' => ['status' => ['from' => 'pending', 'to' => 'confirmed'], 'special_requests' => ['from' => null, 'to' => 'confirmed']],
    ]);
    $stored = DB::table('event_log')->find($entry->id);

    expect(ellLabels($this, $admin))->toBe([
        'event' => 'عُدّل الحجز',
        'reason' => null,
        'fields' => ['status' => 'الحالة', 'special_requests' => 'الطلبات الخاصة'],
        // What a guest typed is never named, even when it reads like a code.
        'values' => ['status' => ['pending' => 'قيد الانتظار', 'confirmed' => 'مؤكد']],
    ])->and(ellLabels($this, $admin, 'en'))->toBe([
        'event' => 'Reservation Updated',
        'reason' => null,
        'fields' => ['status' => 'Status', 'special_requests' => 'Special Requests'],
        'values' => ['status' => ['pending' => 'Pending', 'confirmed' => 'Confirmed']],
    ])->and(DB::table('event_log')->find($entry->id))->toEqual($stored);
});

it('names the fields whose values are hidden or never stored', function () {
    [$admin] = ellEntry([
        'event_type' => 'task.updated',
        'subject_type' => (new Task)->getMorphClass(),
        'subject_name' => 'Clean room 101',
        'changes' => ['priority' => ['from' => 'low', 'to' => 'high'], 'title' => ['from' => 'A', 'to' => 'B']],
        'context' => ['changed_fields' => ['password'], 'hidden_fields' => ['title']],
    ]);

    $labels = ellLabels($this, $admin);

    expect($labels['fields'])->toEqualCanonicalizing(['priority' => 'الأولوية', 'password' => 'كلمة المرور', 'title' => 'العنوان'])
        ->and($labels['values'])->toBe(['priority' => ['low' => 'منخفضة', 'high' => 'عالية']]);
});

it('names the values of an event that stores its own fields', function () {
    [$admin] = ellEntry([
        'event_type' => 'booking.guest_notified',
        'subject_type' => (new Booking)->getMorphClass(),
        'changes' => ['kind' => 'moved', 'status' => 'told', 'whatsapp' => 'sent', 'email' => 'off'],
    ]);

    expect(ellLabels($this, $admin)['values'])->toBe([
        'kind' => ['moved' => 'تغيير الموعد أو النشاط'],
        'status' => ['told' => 'أُبلغ النزيل'],
        'whatsapp' => ['sent' => 'أُرسل'],
        'email' => ['off' => 'متوقف'],
    ]);
});

it('names a known reason code and leaves a typed reason alone', function (string $reason, ?string $label) {
    [$admin] = ellEntry(['event_type' => 'user.sign_in_failed', 'subject_type' => (new User)->getMorphClass(), 'reason' => $reason]);

    expect(ellLabels($this, $admin)['reason'])->toBe($label);
})->with([
    'a code' => ['two_factor', 'رمز التحقق بخطوتين غير صحيح'],
    'typed' => ['Guest phoned to cancel.', null],
]);

it('falls back to readable English for a name it does not know', function () {
    [$admin] = ellEntry(['event_type' => 'spaceship.warp_started', 'subject_type' => null, 'subject_id' => null, 'changes' => ['warp_factor' => ['from' => 1, 'to' => 9]]]);

    expect(ellLabels($this, $admin))->toBe([
        'event' => 'Spaceship Warp Started', 'reason' => null, 'fields' => ['warp_factor' => 'Warp Factor'], 'values' => [],
    ]);
});

it('gives a record\'s history the same names', function () {
    $hotel = cmaHotel();
    $admin = cmaAdmin($hotel);
    $task = Task::create(['hotel_id' => $hotel->id, 'title' => 'Fix the lamp', 'status' => 'pending', 'priority' => 'low']);
    $task->update(['status' => 'in_progress']);

    $labels = cmaRequest($this->withHeaders(['X-Locale' => 'ar']), $admin, 'GET', "/api/history/task/{$task->id}")
        ->assertOk()->json('body.data.0.labels');

    expect($labels['event'])->toBe('عُدّلت المهمة')
        ->and($labels['fields']['status'])->toBe('الحالة')
        ->and($labels['values']['status'])->toBe(['pending' => 'قيد الانتظار', 'in_progress' => 'قيد التنفيذ']);
});

it('names what the log can be filtered by, keeping the codes', function () {
    [$admin] = ellEntry(['event_type' => 'reservation.updated']);

    $choices = cmaRequest($this->withHeaders(['X-Locale' => 'ar']), $admin, 'GET', '/api/event-log/filters')->assertOk()->json('body');

    expect($choices['event_types'])->toBe(['reservation.updated'])
        ->and($choices['labels']['event_types'])->toBe(['reservation.updated' => 'عُدّل الحجز'])
        ->and(array_keys($choices['labels']['subject_types']))->toBe($choices['subject_types'])
        ->and($choices['labels']['subject_types']['room-type'])->toBe('نوع الغرفة');
});
