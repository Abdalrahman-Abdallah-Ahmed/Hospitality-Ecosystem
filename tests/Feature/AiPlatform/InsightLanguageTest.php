<?php

use App\Ai\Agents\InsightsAgent;
use App\Jobs\CreateAiInsightsJob;
use App\Models\AiInsights;
use App\Services\Metering\MeteringService;
use App\Support\Ai\AiCostContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Embeddings;

/*
| Spec 053, US4: an insight is saved once and read by the whole team, so it is
| written in the hotel's default language. Its category and ids stay codes.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Embeddings::fake();
    AiCostContext::reset();
});

afterEach(fn () => AiCostContext::reset());

it('asks for insights in the hotel\'s default language, whatever the reader\'s or the request\'s', function (string $hotelLanguage, string $other, string $expected) {
    $hotel = rapHotel();
    hotelSpeaks($hotel, $hotelLanguage);
    $admin = rapAdmin($hotel);
    $admin->forceFill(['locale' => $other])->save();
    app()->setLocale($other);

    expect((string) InsightsAgent::make(user: $admin->fresh())->instructions())
        ->toContain("Write every title and description in {$expected}")
        ->toContain('never translated')
        ->toContain('("reservation", "task", or "guest_message")');
})->with([
    'Arabic hotel' => ['ar', 'en', 'Arabic'],
    'English hotel' => ['en', 'ar', 'English'],
]);

it('saves Arabic insights with their category and record unchanged', function () {
    $hotel = rapHotel();
    hotelSpeaks($hotel, 'ar');
    $admin = rapAdmin($hotel);
    InsightsAgent::fake([['insights' => [[
        'title' => 'ثلاث حالات وصول دون غرفة', 'description' => 'خصّص الغرف قبل الظهر.',
        'category' => 'general', 'source_id' => $hotel->id, 'citations' => [],
    ]]]]);

    (new CreateAiInsightsJob(['user' => $admin->fresh(), 'insight_type' => 'general']))->handle(app(MeteringService::class));

    $insight = AiInsights::withoutGlobalScopes()->where('hotel_id', $hotel->id)->sole();
    expect($insight->title)->toBe('ثلاث حالات وصول دون غرفة')
        ->and($insight->getRawOriginal('category'))->toBe('general')
        ->and($insight->insightable_id)->toBe($hotel->id);
});
