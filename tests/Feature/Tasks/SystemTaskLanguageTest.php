<?php

use App\Ai\Tools\EscalateToHumanTool;
use App\Models\Hotel;
use App\Models\RoomType;
use App\Models\Task;
use App\Services\BookingCancellationService;
use App\Services\GuestRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 053, FR-030: what the system writes for the whole team is in the hotel's
| default language, whoever acts and whatever their screen is in.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

dataset('hotel and staff languages', [
    'Arabic hotel, English screen' => ['ar', 'en'],
    'English hotel, Arabic screen' => ['en', 'ar'],
]);

function stlTitles(Hotel $hotel): array
{
    return Task::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->orderBy('created_at')->orderBy('id')->pluck('title')->all();
}

it('titles cleaning, inspection and maintenance tasks in the hotel\'s language', function (string $hotelLanguage, string $screen) {
    [$hotel, $type, [$room]] = fdHotel(1);
    hotelSpeaks($hotel, $hotelLanguage);
    $hotel->update(['inspection_required' => true]);
    $admin = adminOfHotel($hotel);
    $this->withHeaders(['X-Locale' => $screen]);

    $reservation = fdBook($hotel, $type, [$room->id]);
    fdPost($this, $admin, "/api/reservation/{$reservation->id}/check-in")->assertOk();
    fdPost($this, $admin, "/api/reservation/{$reservation->id}/check-out")->assertOk();
    $cleaning = Task::where('room_id', $room->id)->sole();

    fdPost($this, $admin, "/api/task/{$cleaning->id}/issues", ['description' => 'Leaking tap'])->assertSuccessful();
    hkSetTaskStatus($this, $admin, $cleaning, 'completed')->assertOk();
    $inspection = Task::where('housekeeping_kind', 'inspection')->sole();
    fdPost($this, $admin, "/api/task/{$inspection->id}/inspection", ['result' => 'fail', 'note' => 'Dust'])->assertOk();
    $again = Task::where('cleaning_reason', 're_clean')->sole();

    $number = $room->room_number;

    expect([$cleaning->title, Task::whereNotNull('source_task_id')->sole()->title, $inspection->title, $again->title, $again->description])->toBe($hotelLanguage === 'ar'
        ? ["تنظيف الغرفة {$number} بعد تسجيل المغادرة", "الغرفة {$number}: Leaking tap", "فحص الغرفة {$number}", "إعادة تنظيف الغرفة {$number}", 'لم تجتز الفحص: Dust']
        : ["Clean room {$number} after check-out", "Room {$number}: Leaking tap", "Inspect room {$number}", "Re-clean room {$number}", 'Failed inspection: Dust']);
})->with('hotel and staff languages');

it('titles a guest\'s requests in the hotel\'s language, keeping the guest\'s words', function (string $hotelLanguage, string $screen) {
    [, $hotel] = gsHotel();
    hotelSpeaks($hotel, $hotelLanguage);
    $guest = gsGuest($hotel, ['preferred_language' => $screen]);
    $reservation = gsInHouse($hotel, $guest);
    $booking = abBook($hotel, abActivity($hotel, ['name' => 'Kayak']), now()->addDay()->toDateString().' 10:00', 1, ['guest_id' => $guest->id]);
    app()->setLocale($screen);

    $change = app(GuestRequestService::class)->requestRoomChange($guest, $hotel, $reservation, $reservation->stays()->first(), 'Too noisy', 'High floor')['task'];
    $cancellation = app(BookingCancellationService::class)->request($booking, $guest, null)['task'];
    $escalation = app(GuestRequestService::class)->escalate($guest, $hotel, $reservation, 'Wants a manager')['task'];

    $date = $booking->scheduled_date->toDateString();

    expect([$change->title, $change->description, $cancellation->title, $escalation->title, $escalation->description])->toBe($hotelLanguage === 'ar'
        ? ['طلب تغيير الغرفة (الغرفة 214)', "Too noisy\nالتفضيل: High floor", "طلب إلغاء: Kayak بتاريخ {$date} ({$booking->reference})", 'نزيل يحتاج إلى مساعدة موظف', 'Wants a manager']
        : ['Room change request (room 214)', "Too noisy\nPreference: High floor", "Cancellation request: Kayak on {$date} ({$booking->reference})", 'Guest needs human assistance', 'Wants a manager']);
})->with('hotel and staff languages');

it('keeps old titles when the hotel changes its language', function () {
    [$hotel, $type, [$room]] = fdHotel(1);
    $admin = adminOfHotel($hotel);
    $reservation = fdBook($hotel, $type, [$room->id]);
    fdPost($this, $admin, "/api/reservation/{$reservation->id}/check-in")->assertOk();
    fdPost($this, $admin, "/api/reservation/{$reservation->id}/check-out")->assertOk();
    $before = stlTitles($hotel);

    hotelSpeaks($hotel, 'ar');

    expect($before)->toBe(["Clean room {$room->room_number} after check-out"])
        ->and(stlTitles($hotel))->toBe($before);
});

it('marks a memory request with a code and titles it in the hotel\'s language', function () {
    [$admin, $hotel] = gsHotel();
    hotelSpeaks($hotel, 'ar');
    $guest = gsGuest($hotel);
    $reservation = gsInHouse($hotel, $guest);
    gsRunTool(new EscalateToHumanTool($guest, $hotel, $reservation), ['reason' => 'Asked', 'request_type' => 'forget_memory', 'detail' => 'vegetarian']);
    $task = Task::withoutGlobalScope('hotel')->where('guest_id', $guest->id)->sole();

    expect($task->title)->toBe('طلب بخصوص الذاكرة — نسيان: vegetarian');

    fdGet($this, $admin, "/api/task/{$task->id}")->assertOk()->assertJsonPath('body.memory_request', 'forget_memory');

    // One titled in English, before the hotel changed its language, keeps its code.
    $task->update(['title' => __('system_tasks.memory_request.see_memories', [], 'en')]);
    expect($task->memoryRequest()?->value)->toBe('see_memories');

    $task->update(['title' => 'Something else']);
    fdGet($this, $admin, "/api/task/{$task->id}")->assertOk()->assertJsonPath('body.memory_request', null);
});

it('describes an automatic room type in the hotel\'s language', function () {
    $hotel = avHotel();
    hotelSpeaks($hotel, 'ar');

    expect(RoomType::resolveFor($hotel->id, 'Deluxe')->description)->toBe('أُنشئ تلقائيًا؛ راجع السعة والسعر.');
});
