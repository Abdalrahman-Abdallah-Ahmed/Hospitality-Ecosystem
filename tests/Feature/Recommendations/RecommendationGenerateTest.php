<?php

use App\Jobs\GenerateActivityRecommendationsJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

it('tells the user to add activities, without queuing the agent, when the hotel has none active', function (bool $withInactive) {
    Queue::fake();
    $hotel = rapHotel();
    [, $reservation] = rapInHouseStay($hotel);

    if ($withInactive) {
        rapActivity($hotel)->update(['is_active' => false]);
    }

    rapRequest($this, rapAdmin($hotel), 'POST', "/api/reservation/{$reservation->id}/recommendations")
        ->assertStatus(422)
        ->assertJsonPath('message', 'This hotel has no active activities to recommend. Add activities first, then generate recommendations again.');

    Queue::assertNotPushed(GenerateActivityRecommendationsJob::class);
})->with([
    'no activities' => [false],
    'only inactive activities' => [true],
]);

it('queues generation when the hotel has an active activity', function () {
    Queue::fake();
    $hotel = rapHotel();
    [, $reservation] = rapInHouseStay($hotel);
    rapActivity($hotel);

    rapRequest($this, rapAdmin($hotel), 'POST', "/api/reservation/{$reservation->id}/recommendations")
        ->assertStatus(202);

    Queue::assertPushed(GenerateActivityRecommendationsJob::class);
});

it('does not count another hotel\'s activities', function () {
    Queue::fake();
    $hotel = rapHotel();
    [, $reservation] = rapInHouseStay($hotel);
    rapActivity(rapHotel());

    rapRequest($this, rapAdmin($hotel), 'POST', "/api/reservation/{$reservation->id}/recommendations")
        ->assertStatus(422);

    Queue::assertNotPushed(GenerateActivityRecommendationsJob::class);
});
