<?php

use App\Ai\Agents\AdminAdvisorAgent;
use App\Ai\Tools\CancelReservationTool;
use App\Ai\Tools\UpdateBookingStatusTool;
use App\Enums\ReservationStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\Request;

/*
 * Spec 041, US4 (contracts/delete-confirmation.md): asked to delete, the
 * Advisor offers the cancellation, and the confirmation says deleting is not
 * possible. The flag changes only that text.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Http::fake();
    Queue::fake();
});

it('says deleting is not possible before a reservation cancellation the admin asked to delete', function (string $locale, string $sentence) {
    $s = aatSeed();
    $tool = new CancelReservationTool($s['hotel']);
    $plain = $tool->confirmationSummary(new Request(['code' => $s['code']]), $locale);

    expect($tool->confirmationSummary(new Request(['code' => $s['code'], 'admin_asked_to_delete' => true]), $locale))
        ->toBe("{$sentence} {$plain}")
        ->and($tool->confirmationSummary(new Request(['code' => $s['code'], 'admin_asked_to_delete' => false]), $locale))
        ->toBe($plain);
})->with([
    'English' => ['en', 'Deleting is not possible. This cancels it instead:'],
    'Arabic' => ['ar', 'لا يمكن الحذف. سيتم الإلغاء بدلًا من ذلك:'],
]);

it('says the same before a booking cancellation the admin asked to delete', function (string $locale) {
    $s = aatSeed();
    $tool = new UpdateBookingStatusTool($s['hotel']);
    $args = ['booking' => $s['booking']->reference, 'status' => 'cancelled', 'reason' => 'Guest asked'];
    $plain = $tool->confirmationSummary(new Request($args), $locale);

    expect($tool->confirmationSummary(new Request([...$args, 'admin_asked_to_delete' => true]), $locale))
        ->toBe(__('advisor.delete_not_possible', [], $locale).' '.$plain)
        ->and($plain)->not->toContain(__('advisor.delete_not_possible', [], $locale));
})->with(['en', 'ar']);

it('cancels only after the admin confirms, recorded as a plain cancellation', function () {
    $s = aatSeed();
    AdminAdvisorAgent::fake([new ToolCall('call_1', 'CancelReservationTool', ['code' => $s['code'], 'admin_asked_to_delete' => true]), 'Done.']);

    $paused = aatChat($this, $s, ['message' => 'Delete reservation '.$s['code']])->assertOk();

    expect($paused->json('body.pending_confirmation.items.0.summary'))->toStartWith('Deleting is not possible. This cancels it instead: Cancel reservation')
        ->and($s['reservation']->fresh()->status)->toBe(ReservationStatus::CONFIRMED);

    // The faked model records the decision without running the paused tool
    // (see AdvisorConfirmationTest), so the confirmed call is run as the
    // framework would: the flag does not change what it does.
    $result = (string) (new CancelReservationTool($s['hotel']))->handle(new Request(['code' => $s['code'], 'admin_asked_to_delete' => true]));

    expect($result)->toContain($s['code'])
        ->and($s['reservation']->fresh()->status)->toBe(ReservationStatus::CANCELLED);
});

it('keeps the never-delete rule in the always-on instructions', function () {
    [$admin] = gsHotel();

    expect((string) AdminAdvisorAgent::make(user: $admin)->instructions())
        ->toContain('Never delete anything')
        ->toContain('admin_asked_to_delete set to true');
});
