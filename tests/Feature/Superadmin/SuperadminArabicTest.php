<?php

use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

/*
| Spec 053, US6: the platform screens in Arabic: one success and one refusal
| for each area, with the same codes and statuses.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
    $this->super = imSuperAdmin();
});

function sarCall(string $method, string $uri, array $payload = [], string $locale = 'ar'): TestResponse
{
    return spRequest(test(), test()->super, $method, "/api/superadmin{$uri}", $payload, ['X-Locale' => $locale]);
}

/** The status, and that every text the reader sees is Arabic. */
function sarArabic(TestResponse $response, int $status): TestResponse
{
    $response->assertStatus($status);
    $texts = [$response->json('message'), ...collect($response->json('errors'))->flatten()->all()];

    expect(array_filter($texts, fn (?string $text) => ! isArabic($text)))->toBe([]);

    return $response;
}

it('answers account and hotel administration in Arabic', function () {
    [, $hotel] = spAccount();

    sarArabic(sarCall('POST', '/accounts', ['name' => 'New', 'slug' => 'new']), 201);
    sarArabic(sarCall('POST', "/hotels/{$hotel->id}/reactivate"), 422);
    sarArabic(sarCall('DELETE', "/accounts/{$hotel->hotel_group_id}"), 422);
    sarArabic(sarCall('POST', '/accounts', ['default_currency' => 'dollar']), 422);
    sarArabic(sarCall('GET', '/dashboard/counts'), 200);
    sarArabic(sarCall('GET', '/dashboard/usage?from='.now()->subYears(3)->toDateString()), 422);
});

it('answers user administration in Arabic', function () {
    [, $hotel] = spAccount();
    $new = ['name' => 'Mona', 'email' => 'mona@example.com', 'role' => 'employee', 'hotel_id' => $hotel->id];

    sarArabic(sarCall('POST', '/users', $new), 201);
    sarArabic(sarCall('POST', '/users', $new), 422);
    sarArabic(sarCall('POST', '/users', [...$new, 'email' => 'b@example.com', 'group_role' => 'owner']), 422);
});

it('answers plans in Arabic', function () {
    $version = blPlan('starter');

    sarArabic(sarCall('GET', '/plans'), 200);
    sarArabic(sarCall('POST', "/plans/{$version->plan_id}/retire"), 200);
    sarArabic(sarCall('POST', '/plans', ['code' => 'starter']), 422);
});

it('answers payments and subscriptions in Arabic', function () {
    [, $account] = pyActive();
    $order = pyRenew($account);
    $payment = ['method' => 'cash', 'reference' => 'R-1', 'received_at' => now()->toDateString()];

    sarArabic(sarCall('GET', "/accounts/{$account->id}/subscription"), 200);
    sarArabic(sarCall('POST', "/orders/{$order->id}/payments", $payment), 201);
    sarArabic(sarCall('POST', "/orders/{$order->id}/payments", $payment), 200);
    sarArabic(sarCall('POST', "/orders/{$order->id}/payments", [...$payment, 'reference' => 'R-2']), 409);
    sarArabic(sarCall('POST', "/orders/{$order->id}/payments", ['method' => 'gateway']), 422);
    sarArabic(sarCall('GET', '/billing/overdue?sort=-total'), 422)->assertJsonPath('body.reason', 'currency_required');
});

it('answers credits and AI cost in Arabic', function () {
    [, $account] = blAccount();

    sarArabic(sarCall('POST', "/accounts/{$account->id}/credits/adjustments", ['credits' => 5, 'reason' => 'Goodwill']), 201);
    sarArabic(sarCall('POST', "/accounts/{$account->id}/credits/adjustments", ['credits' => -5, 'reason' => 'x', 'expires_at' => now()->addMonth()->toDateString()]), 422);
    sarArabic(sarCall('GET', "/accounts/{$account->id}/credits/reconciliation?from=2026-01-01&to=2026-12-01"), 422);

    $cost = sarArabic(sarCall('GET', '/ai-cost'), 200)->json('body');
    expect(isArabic($cost['notes']))->toBeTrue()->and(isArabic($cost['unattributed']['note']))->toBeTrue();
});

it('answers global knowledge in Arabic', function () {
    sarArabic(sarCall('GET', '/knowledge-base-articles'), 200);
    sarArabic(sarCall('GET', '/knowledge/rebuilds'), 200);
    sarArabic(sarCall('POST', '/knowledge-base-articles', []), 422);
});

it('answers support sessions in Arabic', function () {
    [, $hotel] = spAccount();
    $user = spUser($hotel);

    sarArabic(sarCall('POST', "/users/{$user->id}/impersonate"), 200);
    sarArabic(sarCall('POST', "/users/{$user->id}/end-impersonation"), 200)->assertJsonPath('body.ended', 1);
    sarArabic(sarCall('POST', '/impersonation/end', ['token_id' => 999999]), 404);
    sarArabic(sarCall('POST', '/users/'.imSuperAdmin()->id.'/impersonate'), 422);
});

it('gives a reason when staff keep a hotel in its account, the same in both languages', function (string $locale) {
    $from = HotelGroup::create(['name' => 'From', 'slug' => 'from']);
    $to = HotelGroup::create(['name' => 'To', 'slug' => 'to']);
    $hotel = Hotel::create(['hotel_group_id' => $from->id, 'name' => 'Harbor', 'slug' => 'harbor']);
    User::factory()->create(['hotel_id' => $hotel->id, 'hotel_group_id' => $from->id]);

    sarCall('PUT', "/hotels/{$hotel->id}", ['hotel_group_id' => $to->id], $locale)
        ->assertStatus(422)
        ->assertJsonPath('body.reason', 'staff_have_account_role')
        // Held in English until the dashboard reads the reason (spec 053, research R3).
        ->assertJsonPath('message', 'This hotel has staff attached to its account. Clear their account-wide role before moving it to another account.');
})->with(['en', 'ar']);
