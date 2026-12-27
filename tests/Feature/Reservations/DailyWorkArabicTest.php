<?php

use App\Enums\Permission;
use App\Enums\RoomRefusal;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\RoomType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

/*
| Spec 053, US1: a day at the front desk with the dashboard in Arabic, and the
| mistakes made along the way. The codes and facts in `reasons` are what the
| dashboard reads instead of the text (research R3).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);

    [$this->hotel, $this->type, $this->rooms] = fdHotel(2);
    $this->admin = adminOfHotel($this->hotel);
});

function dwCall($test, User $user, string $method, string $uri, array $payload = [], string $language = 'ar'): TestResponse
{
    return $test->withHeaders(['X-API-KEY' => 'test-api-key', 'X-Locale' => $language])
        ->actingAs($user, 'sanctum')
        ->json($method, $uri, $payload);
}

/** @return array<string, mixed> */
function dwPayload(Hotel $hotel, RoomType $type, array $overrides = []): array
{
    return [
        'hotel_id' => $hotel->id,
        'guest_id' => gsGuest($hotel)->id,
        'reservation_id' => 'RES-AR-1',
        'arrival_date' => now()->toDateString(),
        'departure_date' => now()->addDays(2)->toDateString(),
        'status' => 'confirmed',
        'adults' => 1,
        'children' => 0,
        'source' => 'direct',
        'reservation_value' => 200,
        'rooms' => [['room_type_id' => $type->id]],
        ...$overrides,
    ];
}

it('answers a day of front desk work in Arabic', function () {
    $created = dwCall($this, $this->admin, 'POST', '/api/reservation', dwPayload($this->hotel, $this->type))
        ->assertCreated()->assertJsonPath('message', 'تم إنشاء الحجز.');
    $id = $created->json('body.id');
    $line = Reservation::findOrFail($id)->reservationRooms()->sole();

    $assigned = dwCall($this, $this->admin, 'PUT', "/api/reservation/{$id}/rooms", ['assignments' => [['line_id' => $line->id, 'room_id' => $this->rooms[0]->id]]])->assertOk();
    $checkedIn = dwCall($this, $this->admin, 'POST', "/api/reservation/{$id}/check-in")->assertOk();
    $paid = dwCall($this, $this->admin, 'POST', "/api/reservation/{$id}/payments")->assertCreated();
    $checkedOut = dwCall($this, $this->admin, 'POST', "/api/reservation/{$id}/check-out")->assertOk();

    foreach ([$assigned, $checkedIn, $paid, $checkedOut] as $response) {
        expect(isArabic($response->json('message')))->toBeTrue();
    }

    // Codes in the body never follow the language.
    expect($checkedOut->json('body.reservation.status'))->toBe('checked_out');
});

it('names a missing field in Arabic', function () {
    $response = dwCall($this, $this->admin, 'POST', '/api/reservation', dwPayload($this->hotel, $this->type, ['arrival_date' => null, 'rooms' => [[]]]))
        ->assertUnprocessable();

    expect($response->json('errors.arrival_date.0'))->toBe('الحقل تاريخ الوصول مطلوب.')
        ->and($response->json('errors')['rooms.0.room_type_id'][0])->toBe('الحقل نوع الغرفة مطلوب.');
});

it('keeps the English name of a nested field', function () {
    $errors = dwCall($this, $this->admin, 'POST', '/api/reservation', dwPayload($this->hotel, $this->type, ['rooms' => [[]]]), 'en')
        ->assertUnprocessable()->json('errors');

    expect($errors['rooms.0.room_type_id'][0])->toBe('The rooms.0.room_type_id field is required.');
});

it('refuses a room with no availability in Arabic', function () {
    fdBook($this->hotel, $this->type, [null, null]);

    $response = dwCall($this, $this->admin, 'POST', '/api/reservation', dwPayload($this->hotel, $this->type))->assertUnprocessable();

    expect($response->json('message'))->toStartWith('لا توجد غرف متاحة كافية')
        ->and($response->json('shortfalls.0.nights.0.short'))->toBe(1);
});

it('refuses a missing permission in Arabic', function () {
    dwCall($this, fdEmployee($this->hotel, [Permission::RESERVATIONS_VIEW]), 'POST', '/api/reservation', dwPayload($this->hotel, $this->type))
        ->assertForbidden()
        ->assertJsonPath('message', 'ليست لديك صلاحية لتنفيذ هذا الإجراء.')
        ->assertJsonPath('body.reason', 'unauthorized');
});

it('says why a guest cannot check in, with the status named in Arabic', function () {
    $reservation = fdBook($this->hotel, $this->type, [$this->rooms[0]->id], ['status' => 'pending']);

    $message = dwCall($this, $this->admin, 'POST', "/api/reservation/{$reservation->id}/check-in")->assertUnprocessable()->json('message');

    expect($message)->toBe('حالة الحجز: قيد الانتظار؛ لا يمكن تسجيل الوصول إلا للحجوزات المؤكدة.');
});

dataset('languages', ['en', 'ar']);

it('gives a room clash its code and facts', function (string $language) {
    fdBook($this->hotel, $this->type, [$this->rooms[0]->id], ['reservation_id' => 'RES-HOLDER']);
    $reservation = fdBook($this->hotel, $this->type, [null]);
    $line = $reservation->reservationRooms()->sole();
    $expected = ['code' => 'room_booked', 'room_number' => $this->rooms[0]->room_number, 'reservation_code' => 'RES-HOLDER'];

    $assign = dwCall($this, $this->admin, 'PUT', "/api/reservation/{$reservation->id}/rooms", ['assignments' => [['line_id' => $line->id, 'room_id' => $this->rooms[0]->id]]], $language)->assertUnprocessable();
    $edit = dwCall($this, $this->admin, 'PUT', "/api/reservation/{$reservation->id}", ['rooms' => [['id' => $line->id, 'room_id' => $this->rooms[0]->id]]], $language)->assertUnprocessable();

    expect($assign->json('reasons'))->toBe(['assignments.0.room_id' => $expected])
        ->and($edit->json('reasons'))->toBe(['rooms' => $expected])
        ->and($assign->json('errors')['assignments.0.room_id'][0])->toBe($language === 'ar'
            ? "حُجزت الغرفة {$this->rooms[0]->room_number} للحجز RES-HOLDER في ليالٍ متداخلة."
            : "Room {$this->rooms[0]->room_number} is booked for RES-HOLDER on overlapping nights.");
})->with('languages');

it('gives a checked-in room its code and number', function (string $language) {
    $reservation = fdBook($this->hotel, $this->type, [$this->rooms[0]->id]);
    fdPost($this, $this->admin, "/api/reservation/{$reservation->id}/check-in")->assertOk();
    $line = $reservation->reservationRooms()->sole();
    $expected = ['code' => 'room_checked_in', 'room_number' => $this->rooms[0]->room_number];

    $assign = dwCall($this, $this->admin, 'PUT', "/api/reservation/{$reservation->id}/rooms", ['assignments' => [['line_id' => $line->id, 'room_id' => $this->rooms[1]->id]]], $language)->assertUnprocessable();
    $edit = dwCall($this, $this->admin, 'PUT', "/api/reservation/{$reservation->id}", ['rooms' => [['id' => $line->id, 'room_id' => $this->rooms[1]->id]]], $language)->assertUnprocessable();

    expect($assign->json('reasons'))->toBe(['assignments.0.room_id' => $expected])
        ->and($edit->json('reasons'))->toBe(['rooms' => $expected])
        ->and($edit->json('message'))->toStartWith($language === 'ar'
            ? "تم تسجيل الوصول إلى الغرفة {$this->rooms[0]->room_number}؛"
            : "Room {$this->rooms[0]->room_number} is checked in; move the guest");
})->with('languages');

it('gives an oversized party its code and numbers', function (string $language) {
    $response = dwCall($this, $this->admin, 'POST', '/api/reservation', dwPayload($this->hotel, $this->type, ['adults' => 9]), $language)->assertUnprocessable();

    expect($response->json('reasons.rooms'))->toBe([
        'code' => 'party_too_large',
        'adults' => 9,
        'children' => 0,
        'max_occupancy' => $this->type->max_occupancy,
        'adult_capacity' => $this->type->adult_capacity,
    ])->and($response->json('errors.rooms.0'))->toStartWith($language === 'ar'
        ? 'عدد النزلاء (البالغون: 9، الأطفال: 0)'
        : 'The party (9 adults, 0 children)');
})->with('languages');

it('has every room refusal in Arabic', function () {
    foreach (RoomRefusal::cases() as $refusal) {
        expect(isArabic($refusal->text([], 'ar')))->toBeTrue($refusal->value);
    }
});
