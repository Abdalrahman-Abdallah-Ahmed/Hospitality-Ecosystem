<?php

use App\Enums\BillingNoticeKind;
use App\Enums\KnowledgeDocumentFailure;
use App\Enums\NotificationKind;
use App\Models\Booking;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\KnowledgeDocument;
use App\Models\ReservationImport;
use App\Models\StaffRole;
use App\Models\Task;
use App\Notifications\AccessChangedNotification;
use App\Notifications\AdminChangedNotification;
use App\Notifications\AiTaskCreatedNotification;
use App\Notifications\BillingStandingNotification;
use App\Notifications\BookingCancellationRequestedNotification;
use App\Notifications\CreditThresholdNotification;
use App\Notifications\DailySummaryNotification;
use App\Notifications\GuestEscalatedNotification;
use App\Notifications\HousekeepingRoutingNotification;
use App\Notifications\InsightsReadyNotification;
use App\Notifications\KnowledgeDocumentNoticeNotification;
use App\Notifications\MonthlyStatementNotification;
use App\Notifications\ReservationImportNotification;
use App\Notifications\TaskAssignedNotification;
use App\Notifications\TaskCompletedNotification;
use App\Notifications\TaskOverdueNotification;
use App\Notifications\ThresholdNotification;
use App\Notifications\TrialEndingNotification;
use App\Notifications\WhatsAppReservationCreatedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 053, US3: managing the hotel in Arabic. Messages and refusals follow the
| screen, and no staff notice leaves an English word in an Arabic email.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

/** @return array{0: Hotel, 1: Task} a hotel and a task with Arabic names throughout */
function haaTask(): array
{
    $hotel = avHotel();
    $hotel->update(['name' => 'فندق النيل']);
    $guest = Guest::create(['hotel_id' => $hotel->id, 'first_name' => 'ليلى', 'last_name' => 'حسن']);
    $booking = Booking::create([
        'hotel_id' => $hotel->id, 'guest_id' => $guest->id, 'reference' => 'BK-1', 'item_name' => 'رحلة بحرية', 'pax' => 2,
        'status' => 'confirmed', 'charge_model' => 'pay_on_site', 'origin' => 'staff',
    ]);

    return [$hotel, Task::create([
        'hotel_id' => $hotel->id, 'title' => 'إصلاح المصباح', 'status' => 'pending', 'priority' => 'high', 'created_by' => 'manual',
        'guest_id' => $guest->id, 'booking_id' => $booking->id, 'due_date' => now(),
    ])];
}

it('leaves no English word in an Arabic staff email', function (Closure $notice) {
    [$hotel, $task] = haaTask();
    $user = adminOfHotel($hotel);
    $user->forceFill(['name' => 'منى'])->save();
    app()->setLocale('ar');

    $mail = $notice($hotel, $task)->toMail($user);
    $text = implode("\n", [$mail->subject, $mail->greeting, ...$mail->introLines, ...$mail->outroLines, (string) $mail->actionText]);

    // Codes such as a booking reference or a currency are written in capitals.
    expect($text)->toMatch('/\p{Arabic}/u')
        ->and(preg_match_all('/[A-Za-z]*[a-z][A-Za-z]+/', $text, $words) ? $words[0] : [])->toBe([]);
})->with([
    'task assigned' => [fn (Hotel $h, Task $t) => new TaskAssignedNotification($t)],
    'task by AI' => [fn (Hotel $h, Task $t) => new AiTaskCreatedNotification($t)],
    'task completed' => [fn (Hotel $h, Task $t) => new TaskCompletedNotification($t, null)],
    'task overdue' => [fn (Hotel $h, Task $t) => new TaskOverdueNotification($t, 'assignee')],
    'cancellation requested' => [fn (Hotel $h, Task $t) => new BookingCancellationRequestedNotification($t)],
    'no team' => [fn (Hotel $h, Task $t) => new HousekeepingRoutingNotification($h, 'no_team', $t)],
    'no members' => [fn (Hotel $h, Task $t) => new HousekeepingRoutingNotification($h, 'no_members', $t)],
    'guest escalated' => [fn (Hotel $h, Task $t) => new GuestEscalatedNotification($t)],
    'insights ready' => [fn (Hotel $h) => new InsightsReadyNotification($h->id, 3)],
    'arrivals without a room' => [fn (Hotel $h) => new DailySummaryNotification(NotificationKind::SUMMARY_ARRIVALS_WITHOUT_ROOM, $h->id, '2026-12-27', 2, [])],
    'AI cap reached' => [fn (Hotel $h) => new ThresholdNotification(NotificationKind::AI_CAP_REACHED, $h->id, 10, 10)],
    'credit limit near' => [fn (Hotel $h) => new ThresholdNotification(NotificationKind::CREDIT_LIMIT_NEAR, $h->id, 8, 10)],
    'credits at 80' => [fn (Hotel $h) => new CreditThresholdNotification(80, 20, $h->hotel_group_id)],
    'credits at 100' => [fn (Hotel $h) => new CreditThresholdNotification(100, 0, $h->hotel_group_id)],
    'grace started' => [fn (Hotel $h) => new BillingStandingNotification(BillingNoticeKind::GRACE_STARTED, $h->hotel_group_id)],
    'suspended' => [fn (Hotel $h) => new BillingStandingNotification(BillingNoticeKind::SUSPENDED, $h->hotel_group_id)],
    'trial ending' => [fn (Hotel $h) => new TrialEndingNotification(3)],
    'trial ended' => [fn (Hotel $h) => new TrialEndingNotification(0)],
    'monthly statement' => [fn (Hotel $h) => new MonthlyStatementNotification(['from' => '2026-11-01', 'to' => '2026-11-30', 'credits_used' => 5, 'topups' => 1, 'payments' => 1, 'paid' => ['USD' => 5000]])],
    'admin changed' => [fn (Hotel $h) => new AdminChangedNotification('id', 'سامي', 'promoted')],
    'access changed' => [fn (Hotel $h) => new AccessChangedNotification($h->id, 'موظف الاستقبال', AccessChangedNotification::ROLE_CHANGED)],
    'knowledge failed' => [fn (Hotel $h) => new KnowledgeDocumentNoticeNotification((new KnowledgeDocument)->forceFill(['hotel_id' => $h->id, 'title' => 'دليل']), KnowledgeDocumentFailure::NO_TEXT)],
    'import finished' => [fn (Hotel $h) => new ReservationImportNotification((new ReservationImport)->forceFill(['hotel_id' => $h->id, 'file_name' => 'ملف', 'status' => 'completed', 'imported' => 4, 'invalid' => 1]))],
]);

it('writes the new WhatsApp reservation email in Arabic', function () {
    [$hotel, $type, [$room]] = fdHotel(1);
    $reservation = fdBook($hotel, $type, [$room->id]);
    app()->setLocale('ar');

    $lines = implode("\n", (new WhatsAppReservationCreatedNotification($reservation->fresh()))->toMail(adminOfHotel($hotel))->introLines);

    expect($lines)->toContain('**الحالة:** مؤكد', '**الإقامة:** من ', '**الغرف:** 1 ×', '**الحجز:** '.$reservation->reservation_id);
});

it('answers hotel administration in Arabic', function () {
    [$owner] = hsOwner();
    $this->withHeaders(['X-Locale' => 'ar']);

    $role = hsCall($owner, 'POST', '/api/staff-roles', ['name' => 'Desk', 'permissions' => []])
        ->assertCreated()->assertJsonPath('message', 'تم إنشاء الدور الوظيفي.')->json('body.id');
    hsCall($owner, 'POST', '/api/staff-roles', ['permissions' => ['guests.fly']])
        ->assertStatus(422)->assertJsonPath('errors.name.0', fn (string $message) => str_contains($message, 'الاسم') && ! preg_match('/[a-z]{3}/', $message));

    fdEmployee(Hotel::find($owner->hotel_id), [])->forceFill(['staff_role_id' => $role])->save();
    hsCall($owner, 'DELETE', "/api/staff-roles/{$role}")
        ->assertStatus(422)->assertJsonPath('message', 'ما زال هذا الدور الوظيفي مسندًا إلى موظفين. غيّر أدوارهم قبل حذفه.');

    expect(StaffRole::find($role))->not->toBeNull();
});

it('names a setting in Arabic when it is refused', function () {
    [$owner] = hsOwner();
    $this->withHeaders(['X-Locale' => 'ar']);

    hsCall($owner, 'PATCH', '/api/settings/hotel/ai_concierge', ['values' => ['daily_message_cap' => 0]])
        ->assertStatus(422)
        ->assertJsonPath('errors', fn (array $errors) => str_contains($errors['values.daily_message_cap'][0], 'الحد اليومي للرسائل'));
});

it('answers setup, billing and knowledge in Arabic', function (string $method, string $uri, array $payload, int $status, string $message) {
    [$owner] = hsOwner();

    hsCall($owner, $method, $uri, $payload);
    $this->withHeaders(['X-Locale' => 'ar']);

    hsCall($owner, $method, $uri, $payload)->assertStatus($status)->assertJsonPath('message', $message);
})->with([
    'set up twice' => ['POST', '/api/hotel-setup', ['answers' => ['property_type' => 'camp'], 'preset' => 'camp'], 409, 'سبق إعداد هذا الفندق.'],
    'subscription' => ['GET', '/api/subscription', [], 200, 'تم جلب الاشتراك.'],
    'cancel a trial' => ['POST', '/api/subscription/cancel', [], 422, 'لا يمكن إلغاء سوى اشتراك فعال.'],
    'credits' => ['GET', '/api/credits', [], 200, 'تم جلب رصيد الذكاء الاصطناعي.'],
    'articles' => ['GET', '/api/knowledge-base-articles', [], 200, 'تم جلب المقالات.'],
    'policies' => ['GET', '/api/hotel-policy', [], 200, 'تم جلب سياسات الفندق.'],
]);
