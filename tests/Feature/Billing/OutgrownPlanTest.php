<?php

use App\Enums\BillingNoticeKind;
use App\Enums\SubscriptionState;
use App\Enums\UserRole;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Models\EventLog;
use App\Models\Hotel;
use App\Models\Order;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\BillingStandingNotification;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\PlanChanges;
use App\Services\Billing\Subscriptions;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 045, User Story 3: a scheduled plan, a version migration or the Free
| plan is checked at the moment it would apply. One the account has outgrown is
| dropped, skipped or refused, with a notice that names the hotel only to those
| who can open it (R7 to R9; Q11 to Q13, Q18, Q19).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

function ogRun(): void
{
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));
}

/** Rooms added straight to the hotel, past any limit: how an account outgrows a plan. */
function ogGrow(Hotel $hotel, int $rooms): void
{
    avRooms($hotel, avType($hotel, 'More-'.uniqid()), $rooms);
}

/** @return list<EventLog> */
function ogEvents(string $type): array
{
    return TenantContext::withoutScope(fn () => EventLog::query()->where('event_type', $type)->get()->all());
}

/** The notices of one kind a user was sent. */
function ogNotices(User $user, BillingNoticeKind $kind)
{
    return Notification::sent($user, BillingStandingNotification::class)->filter(fn ($n) => $n->kind === $kind);
}

function ogEndOfPeriod($test, $subscription): void
{
    $test->travelTo($subscription->fresh()->currentPeriod->ends_at->copy()->addMinute());
}

it('drops a scheduled plan the account has outgrown, renews on the current plan and tells the owner once (Q11)', function () {
    [$owner, $account, [$hotel]] = blAccount([20]);
    $subscription = blActivate($account, blPlan('big', 200_000));
    $small = blPlan('small', 100_000, maxRooms: 30);
    app(PlanChanges::class)->change($subscription, $small, null);
    expect($subscription->fresh()->scheduled_plan_version_id)->toBe($small->id);

    ogGrow($hotel, 15);
    ogEndOfPeriod($this, $subscription);
    ogRun();
    ogRun();

    $subscription->refresh();
    expect($subscription->terms['plan_code'])->toBe('big')
        ->and($subscription->scheduled_plan_version_id)->toBeNull()
        ->and($subscription->currentPeriod->order->net_minor)->toBe(200_000);

    expect(ogEvents('billing.scheduled_change_dropped')[0]->context)
        ->toMatchArray(['plan_version_id' => $small->id, 'limit' => 'rooms', 'max' => 30, 'current' => 35, 'hotel_id' => $hotel->id]);

    $notices = ogNotices($owner, BillingNoticeKind::CHANGE_DROPPED);
    expect($notices)->toHaveCount(1)
        ->and($notices->first()->facts)->toMatchArray(['plan' => 'Small', 'limit' => 'rooms', 'max' => 30, 'current' => 35])
        ->and($notices->first()->facts['hotel'])->toBe(['id' => $hotel->id, 'name' => $hotel->name]);
});

it('keeps custom terms when the scheduled plan is dropped (Q11)', function () {
    [, $account, [$hotel]] = blAccount([20]);
    $subscription = blActivate($account, blPlan('big', 200_000));
    app(PlanChanges::class)->change($subscription, blPlan('small', 100_000, maxRooms: 30), null);
    app(Subscriptions::class)->setCustomTerms($subscription->fresh(), ['price_minor' => 150_000], 'Deal');

    ogGrow($hotel, 15);
    ogEndOfPeriod($this, $subscription);
    ogRun();

    $subscription->refresh();
    expect($subscription->has_custom_terms)->toBeTrue()
        ->and($subscription->terms['price_minor'])->toBe(150_000)
        ->and($subscription->currentPeriod->order->net_minor)->toBe(150_000);
});

it('still applies a scheduled plan the account fits', function () {
    [$owner, $account] = blAccount([20]);
    $subscription = blActivate($account, blPlan('big', 200_000));
    app(PlanChanges::class)->change($subscription, blPlan('small', 100_000, maxRooms: 30), null);

    ogEndOfPeriod($this, $subscription);
    ogRun();

    expect($subscription->fresh()->terms['plan_code'])->toBe('small')
        ->and($subscription->fresh()->currentPeriod->order->net_minor)->toBe(100_000)
        ->and(ogEvents('billing.scheduled_change_dropped'))->toBe([])
        ->and(ogNotices($owner, BillingNoticeKind::CHANGE_DROPPED))->toHaveCount(0);
});

it('drops an outgrown scheduled plan when a period restarts after a billing suspension too', function () {
    [$owner, $account, [$hotel]] = blAccount([20]);
    $subscription = blActivate($account, blPlan('big', 200_000));
    app(PlanChanges::class)->change($subscription, blPlan('small', 100_000, maxRooms: 30), null);
    ogGrow($hotel, 15);

    app(Subscriptions::class)->locked($subscription, fn ($locked) => app(Subscriptions::class)->restartPeriod($locked, now()->addDay()));

    expect($subscription->fresh()->terms['plan_code'])->toBe('big')
        ->and($subscription->fresh()->scheduled_plan_version_id)->toBeNull()
        ->and(ogNotices($owner, BillingNoticeKind::CHANGE_DROPPED))->toHaveCount(1);
});

it('expires a cancelled account over the Free plan\'s limits, makes no order and tells the owner (Q12)', function () {
    $free = blFreePlan(maxHotels: 1, maxRooms: 30);
    [$owner, $account, [$hotel]] = blAccount([20]);
    $subscription = blActivate($account, blPlan('starter'));
    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => $free->plan_id])->assertStatus(202);

    ogGrow($hotel, 15);
    $orders = Order::where('hotel_group_id', $account->id)->count();
    ogEndOfPeriod($this, $subscription);
    ogRun();

    expect($subscription->fresh()->state)->toBe(SubscriptionState::EXPIRED)
        ->and(Order::where('hotel_group_id', $account->id)->count())->toBe($orders);

    $notices = ogNotices($owner, BillingNoticeKind::FREE_NOT_FITTING);
    expect($notices)->toHaveCount(1)
        ->and($notices->first()->facts)->toMatchArray(['limit' => 'rooms', 'max' => 30, 'current' => 35])
        ->and($notices->first()->facts['hotel']['name'])->toBe($hotel->name);
});

it('does not tell an account that owes an order about limits (Q12)', function () {
    blFreePlan(maxHotels: 1, maxRooms: 30);
    [$owner, $account, [$hotel]] = blAccount([20]);
    $subscription = blActivate($account, blPlan('starter'));
    blLegacyHotelAddedOrder($subscription);
    app(Subscriptions::class)->cancel($subscription);

    ogGrow($hotel, 15);
    $this->travelTo($subscription->fresh()->currentPeriod->ends_at->copy()->addDays(8));
    ogRun();

    expect($subscription->fresh()->state)->toBe(SubscriptionState::EXPIRED)
        ->and(ogNotices($owner, BillingNoticeKind::FREE_NOT_FITTING))->toHaveCount(0);
});

it('keeps the current version when a migration is outgrown, without a notice, and still tries the scheduled change behind it (Q13)', function () {
    [$owner, $account, [$hotel]] = blAccount([20]);
    $v1 = blPlan('a', 200_000);
    $subscription = blActivate($account, $v1);
    $catalogue = app(PlanCatalogue::class);
    $v2 = $catalogue->publishVersion($catalogue->createVersion($v1->plan, ['max_rooms_per_hotel' => 30]));
    expect($catalogue->migrateSubscribers($v1, $v2))->toBe(1);

    $other = blPlan('b', 100_000, maxRooms: 100);
    app(PlanChanges::class)->change($subscription->fresh(), $other, null);

    ogGrow($hotel, 15);
    ogEndOfPeriod($this, $subscription);
    ogRun();

    $subscription->refresh();
    expect($subscription->terms['plan_code'])->toBe('b')
        ->and($subscription->migrate_to_plan_version_id)->toBeNull()
        ->and($subscription->scheduled_plan_version_id)->toBeNull()
        ->and(ogEvents('billing.migration_skipped')[0]->context)->toMatchArray(['plan_version_id' => $v2->id, 'limit' => 'rooms', 'max' => 30, 'current' => 35])
        ->and(ogNotices($owner, BillingNoticeKind::CHANGE_DROPPED))->toHaveCount(0);
});

it('keeps the current version when only a migration is outgrown (Q13)', function () {
    [$owner, $account, [$hotel]] = blAccount([20]);
    $v1 = blPlan('a', 200_000);
    $subscription = blActivate($account, $v1);
    $catalogue = app(PlanCatalogue::class);
    $v2 = $catalogue->publishVersion($catalogue->createVersion($v1->plan, ['max_rooms_per_hotel' => 30]));
    $catalogue->migrateSubscribers($v1, $v2);

    ogGrow($hotel, 15);
    ogEndOfPeriod($this, $subscription);
    ogRun();

    expect($subscription->fresh()->plan_version_id)->toBe($v1->id)
        ->and($subscription->fresh()->migrate_to_plan_version_id)->toBeNull()
        ->and($subscription->fresh()->currentPeriod->order->net_minor)->toBe(200_000)
        ->and(ogNotices($owner, BillingNoticeKind::CHANGE_DROPPED))->toHaveCount(0);
});

it('names the hotel only to those who can reach it, in the mail and the inbox (Q18)', function () {
    [$owner, $account, [$mine, $other]] = blAccount([20, 20]);
    $admin = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $mine->id, 'hotel_group_id' => $account->id]);
    $subscription = blActivate($account, blPlan('big', 200_000));
    app(PlanChanges::class)->change($subscription, blPlan('small', 100_000, maxRooms: 30), null);

    ogGrow($other, 15);
    ogEndOfPeriod($this, $subscription);
    ogRun();

    $forOwner = ogNotices($owner, BillingNoticeKind::CHANGE_DROPPED)->sole();
    $forAdmin = ogNotices($admin, BillingNoticeKind::CHANGE_DROPPED)->sole();

    expect($forOwner->toArray($owner))->toMatchArray(['current' => 35])
        ->and($forOwner->toArray($owner)['hotel']['name'])->toBe($other->name)
        ->and($forOwner->toArray($owner)['body'])->toContain($other->name)
        ->and(implode(' ', $forOwner->toMail($owner)->introLines))->toContain($other->name);

    $inbox = $forAdmin->toArray($admin);
    $mail = implode(' ', [...$forAdmin->toMail($admin)->introLines, $forAdmin->toMail($admin)->subject]);

    expect($inbox['hotel'])->toBeNull()
        ->and($inbox)->not->toHaveKey('current')
        ->and($inbox['body'])->not->toContain($other->name)->not->toContain('35')
        ->and($inbox['body'])->toContain('30')
        ->and($mail)->not->toContain($other->name)->not->toContain('35');
});

it('starts a plan whose choice was outgrown before payment, then refuses a room (Q19)', function () {
    [$owner, $account, [$hotel]] = blAccount([20]);
    $version = blPlan('capped', maxRooms: 30);
    $subscription = app(Subscriptions::class)->choose($account->subscription, $version, $owner);

    ogGrow($hotel, 15);
    blPay($subscription->fresh()->pendingOrder, 'late');

    expect($subscription->fresh()->state)->toBe(SubscriptionState::ACTIVE)
        ->and($subscription->fresh()->plan_version_id)->toBe($version->id);

    spRequest($this, $owner, 'POST', '/api/room', ['hotel_id' => $hotel->id, 'room_number' => 'Z1', 'room_type_id' => roomTypeIdFor($hotel)], ['X-Hotel-Id' => $hotel->id])
        ->assertStatus(422)
        ->assertJsonPath('body.reason', 'plan_limit')
        ->assertJsonPath('body.current', 35);
});

it('ends a deleted account\'s subscription as read-only without stopping the others', function (string $ending) {
    blFreePlan();
    [, $deleted] = blAccount([1]);
    [, $live] = blAccount([1]);

    if ($ending === 'cancellation') {
        $version = blPlan('starter');
        foreach ([$deleted, $live] as $account) {
            app(Subscriptions::class)->cancel(blActivate($account, $version));
        }
    }

    $deleted->delete();
    $this->travelTo(now()->addMonthsNoOverflow(2));
    ogRun();

    expect(Subscription::where('hotel_group_id', $deleted->id)->sole()->state)->toBe(SubscriptionState::EXPIRED)
        ->and(Subscription::where('hotel_group_id', $live->id)->sole()->state)->not->toBe(SubscriptionState::TRIAL)
        ->and(Subscription::where('hotel_group_id', $live->id)->sole()->state)->not->toBe(SubscriptionState::CANCELLED);
})->with(['trial', 'cancellation']);

it('renews a deleted account on its scheduled plan without stopping the others', function () {
    [, $deleted] = blAccount([1]);
    $subscription = blActivate($deleted, blPlan('big', 200_000));
    app(PlanChanges::class)->change($subscription, blPlan('small', 100_000, maxRooms: 30), null);

    $deleted->delete();
    ogEndOfPeriod($this, $subscription);
    ogRun();

    expect($subscription->fresh()->terms['plan_code'])->toBe('small');
});
