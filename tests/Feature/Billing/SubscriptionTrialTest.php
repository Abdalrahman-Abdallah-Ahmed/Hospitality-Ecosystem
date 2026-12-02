<?php

use App\Enums\SubscriptionState;
use App\Enums\UserRole;
use App\Events\Billing\TrialStarted;
use App\Models\HotelGroup;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

/*
| Spec 034, US1: every account starts on a 14-day trial with a credit allowance.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

it('starts a trial when a hotel owner registers (US1-1)', function () {
    $this->travelTo(now()->startOfMinute());

    $this->withHeaders(apiHeaders())->postJson('/api/register', [
        'name' => 'Owner',
        'email' => 'owner@example.test',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
        'hotel' => ['name' => 'Nile View', 'city' => 'Aswan'],
    ])->assertCreated();

    $owner = User::where('email', 'owner@example.test')->firstOrFail();

    blCall($owner, 'GET', '/api/subscription')
        ->assertOk()
        ->assertJsonPath('body.state', 'trial')
        ->assertJsonPath('body.trial.days_remaining', 14)
        ->assertJsonPath('body.trial.credit_allowance', config('billing.trial_credit_allowance'))
        ->assertJsonPath('body.trial.hotel_limit', 1)
        ->assertJsonPath('body.plan', null)
        ->assertJsonPath('body.can_change_plan', true);

    expect($owner->account()->subscription->trial_ends_at->equalTo(now()->addDays(14)))->toBeTrue();
});

it('shows the trial to another admin who reaches the whole account (US1-2)', function () {
    [, , [$hotel]] = blAccount();
    $admin = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $hotel->id]);

    blCall($admin, 'GET', '/api/subscription')
        ->assertOk()
        ->assertJsonPath('body.state', 'trial')
        ->assertJsonPath('body.can_change_plan', false);
});

it('refuses nothing during a trial (US1-3)', function () {
    [$owner] = blAccount();

    blCall($owner, 'POST', '/api/activity-category', ['name' => 'Tours', 'hotel_id' => $owner->hotel_id])->assertCreated();
});

it('starts a trial for an account a super admin creates (US1-4)', function () {
    Event::fake([TrialStarted::class]);

    $this->withHeaders(apiHeaders())
        ->actingAs(User::factory()->role(UserRole::SUPER_ADMIN)->create(), 'sanctum')
        ->postJson('/api/superadmin/accounts', ['name' => 'Delta Group', 'slug' => 'delta-group'])
        ->assertCreated();

    $account = HotelGroup::where('slug', 'delta-group')->firstOrFail();

    expect($account->subscription->state)->toBe(SubscriptionState::TRIAL)
        ->and(Subscription::count())->toBe(1);

    Event::assertDispatchedTimes(TrialStarted::class, 1);
});
