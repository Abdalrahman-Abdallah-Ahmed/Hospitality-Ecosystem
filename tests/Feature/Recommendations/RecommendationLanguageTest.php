<?php

use App\Ai\Agents\RecommendationAgent;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 053, US4: a recommendation's reason is written in the hotel's default
| language, and the approval screens answer in the request's.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

it('asks for reasons in the hotel\'s default language, whatever the guest\'s or the request\'s', function (string $hotelLanguage, string $other, string $expected) {
    $hotel = rapHotel();
    hotelSpeaks($hotel, $hotelLanguage);
    [, $reservation] = rapInHouseStay($hotel, ['preferred_language' => $other]);
    app()->setLocale($other);

    expect((string) RecommendationAgent::make(hotel: $hotel->fresh(), reservation: $reservation)->instructions())
        ->toContain("Write every reason in {$expected}")
        ->toContain('ids are codes');
})->with([
    'Arabic hotel' => ['ar', 'en', 'Arabic'],
    'English hotel' => ['en', 'ar', 'English'],
]);

it('answers the approval screens in Arabic, and leaves the saved reason and the codes alone', function () {
    $hotel = rapHotel();
    [, $reservation] = rapInHouseStay($hotel);
    $recommendation = rapRecommendation($reservation, rapActivity($hotel), 'pending_approval', ['reason' => 'Good for families.']);
    $admin = rapAdmin($hotel);
    $this->withHeaders(['X-Locale' => 'ar']);

    rapRequest($this, $admin, 'POST', "/api/recommendation/{$recommendation->id}/approve")
        ->assertOk()
        ->assertJsonPath('message', 'تم اعتماد التوصية.')
        ->assertJsonPath('body.status', 'approved')
        ->assertJsonPath('body.reason', 'Good for families.');
    rapRequest($this, $admin, 'POST', "/api/recommendation/{$recommendation->id}/approve")
        ->assertStatus(422)
        ->assertJsonPath('message', 'لم يعد من الممكن اعتماد هذه التوصية (حالتها: معتمدة).');
    rapRequest($this, $admin, 'GET', '/api/recommendation?status=nonsense')
        ->assertStatus(422)
        ->assertJsonPath('errors.status.0', 'حالة غير معروفة [nonsense].');
    rapRequest($this, $admin, 'POST', '/api/recommendations/decide', ['action' => 'approve'])
        ->assertStatus(422)
        ->assertJsonPath('errors.ids.0', fn (string $error) => str_contains($error, 'التوصيات المختارة'));
});
