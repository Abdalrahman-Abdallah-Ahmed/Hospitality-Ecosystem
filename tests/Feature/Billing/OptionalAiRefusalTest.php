<?php

use App\Ai\Agents\GuestMemoryAgent;
use App\Ai\Agents\InsightsAgent;
use App\Enums\GuestMemoryExtractionStatus;
use App\Jobs\CreateAiInsightsJob;
use App\Models\AiActivity;
use App\Models\GuestMemoryExtraction;
use App\Services\StayLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;

/*
| Spec 035, US2: scheduled optional AI ends quietly at 0 credits, records why,
| and is not retried (FR-017, FR-022).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
    Sleep::fake();
});

it('ends an insights run without prompting, recording credits_exhausted', function () {
    InsightsAgent::fake()->preventStrayPrompts();
    [$owner, $account] = blAccount();
    crDrain($account);

    Bus::dispatchSync(new CreateAiInsightsJob(['user' => $owner]));

    InsightsAgent::assertNeverPrompted();
    expect(AiActivity::withoutGlobalScope('hotel')->latest('id')->first()?->reason)->toBe('credits_exhausted');
});

it('stops a guest memory extraction as skipped for credits', function () {
    GuestMemoryAgent::fake()->preventStrayPrompts();
    $hotel = cmaHotel();
    [$guest, , $stay] = rapInHouseStay($hotel);
    cmaGuestConversation($guest, [
        ['role' => 'user', 'content' => 'I am vegetarian, any dinner ideas?', 'at' => now()->subHours(3)],
        ['role' => 'assistant', 'content' => 'Try our garden tasting menu.', 'at' => now()->subHours(3)->addMinute()],
    ]);
    crDrain($hotel->hotelGroup);

    // Check-out queues the extraction (run inline here).
    app(StayLifecycleService::class)->checkOut($stay->fresh());

    GuestMemoryAgent::assertNeverPrompted();
    // Retried by the daily schedule, like the spend ceiling; final after the last round.
    $extraction = GuestMemoryExtraction::withoutGlobalScope('hotel')->where('guest_id', $guest->id)->sole();

    expect($extraction->status)->toBe(GuestMemoryExtractionStatus::PENDING_RETRY)
        ->and($extraction->last_error)->toBe('credits_exhausted')
        ->and($extraction->retry_at->isFuture())->toBeTrue();
});
