<?php

use App\Enums\ActorKind;
use App\Enums\UserRole;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Models\EventLog;
use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Models\KnowledgeBaseArticle;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Audit\EventLogger;
use App\Support\Audit\HistorySubjects;
use App\Support\Localization\Labels;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Spec 054: the platform's own log, read by super admins only.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

function selGet($test, User $user, string $query = '', array $headers = []): TestResponse
{
    return spRequest($test, $user, 'GET', '/api/superadmin/event-log'.$query, [], $headers);
}

/** @return list<array<string, mixed>> */
function selEntries($test, User $user, string $query = ''): array
{
    return selGet($test, $user, $query)->assertOk()->json('body.data');
}

/**
 * One platform row, written as the logger would.
 *
 * @param  array<string, mixed>  $attributes
 */
function selRow(array $attributes = []): string
{
    return EventLog::create([
        'event_type' => 'platform.account.updated',
        'subject_type' => (new HotelGroup)->getMorphClass(),
        'subject_id' => (string) Str::uuid7(),
        'actor_kind' => ActorKind::SYSTEM->value,
        'occurred_at' => '2026-06-15 12:00:00',
        'is_platform' => true,
        ...$attributes,
    ])->id;
}

/** @return list<string> */
function selIds($test, User $user, string $query): array
{
    return array_column(selEntries($test, $user, '?per_page=100&'.$query), 'id');
}

it('lists what every super admin did, newest first, with names, reason and changes', function () {
    [$one, $two] = [imSuperAdmin(), imSuperAdmin()];
    $account = HotelGroup::create(['name' => 'Acme', 'slug' => 'acme']);
    $hotel = Hotel::create(['hotel_group_id' => $account->id, 'name' => 'Harbor', 'slug' => 'harbor']);
    $plan = blPlan('pro');
    DB::table('event_log')->delete();

    $this->withHeaders(apiHeaders())->actingAs($one, 'sanctum')->putJson("/api/superadmin/hotels/{$hotel->id}", ['name' => 'Harbor Two'])->assertOk();
    $this->travel(1)->minutes();
    $this->withHeaders(apiHeaders())->actingAs($two, 'sanctum')->postJson("/api/superadmin/plans/{$plan->plan_id}/retire")->assertOk();
    $this->travel(1)->minutes();
    $this->withHeaders(apiHeaders())->actingAs($two, 'sanctum')->postJson("/api/superadmin/accounts/{$account->id}/suspend", ['reason' => 'Unpaid'])->assertOk();

    [$suspended, $retired, $edited] = selEntries($this, $one);

    expect(array_keys($suspended))->toEqualCanonicalizing([
        'id', 'occurred_at', 'event_type', 'result', 'reason', 'actor_kind', 'actor', 'impersonated_user_id', 'account', 'subject', 'changes', 'labels', 'context',
    ])
        ->and($suspended['event_type'])->toBe('platform.account.suspended')
        ->and($suspended['result'])->toBe('succeeded')
        ->and($suspended['actor'])->toBe(['type' => 'user', 'id' => $two->id, 'name' => $two->name])
        ->and($suspended['account'])->toBe(['id' => $account->id, 'name' => 'Acme'])
        ->and($suspended['subject'])->toBe(['type' => 'hotel-account', 'id' => $account->id, 'name' => 'Acme'])
        ->and($suspended['context']['reason'])->toBe('Unpaid')
        ->and($retired['event_type'])->toBe('billing.plan_retired')
        ->and($retired['subject']['type'])->toBe('plan')
        ->and($retired['subject']['name'])->toBe('Pro')
        ->and($retired['account'])->toBeNull()
        ->and($edited['actor']['id'])->toBe($one->id)
        ->and($edited['changes']['name'])->toBe(['from' => 'Harbor', 'to' => 'Harbor Two']);
});

it('shows the IP address, which a hotel is never shown', function () {
    $super = imSuperAdmin();
    selRow(['actor_kind' => 'user', 'actor_type' => $super->getMorphClass(), 'actor_id' => $super->id, 'context' => ['ip' => '203.0.113.7']]);

    expect(selEntries($this, $super)[0]['context']['ip'])->toBe('203.0.113.7');
});

it('names the system when a subscription ends on its own', function () {
    [, $account] = blAccount([1]);
    $subscription = $account->subscription()->firstOrFail();
    Subscription::query()->whereKey($subscription->id)->update(['trial_ends_at' => now()->subDay()]);
    DB::table('event_log')->delete();

    app()->call([new AdvanceSubscriptionsJob, 'handle']);

    $entry = selEntries($this, imSuperAdmin())[0];

    expect($entry['event_type'])->toBe('billing.expired')
        ->and($entry['actor_kind'])->toBe('system')
        ->and($entry['actor'])->toBeNull()
        ->and($entry['account']['id'])->toBe($account->id);
});

it('shows a support session starting and ending, and nothing done inside it', function () {
    $super = imSuperAdmin();
    $hotel = cmaHotel();
    $admin = cmaAdmin($hotel);
    $guest = gsGuest($hotel);
    DB::table('event_log')->delete();

    $token = impersonationTokenFor($this, $super, $admin);
    imRequest($this, $token, 'PUT', "/api/guest/{$guest->id}", ['first_name' => 'Changed'])->assertOk();
    imRequest($this, $token, 'POST', '/api/logout')->assertOk();

    $entries = selEntries($this, $super);

    expect(array_column($entries, 'event_type'))->toEqualCanonicalizing(['platform.impersonation.ended', 'platform.impersonation.started']);

    foreach ($entries as $entry) {
        expect($entry['actor']['id'])->toBe($super->id)
            ->and($entry['subject']['name'])->toBe($admin->name)
            ->and($entry['impersonated_user_id'])->toBe($admin->id);
    }
});

it('holds no hotel event, even one that has lost its hotel, and no shared knowledge', function () {
    $super = imSuperAdmin();
    $hotel = makeHotel();
    DB::table('event_log')->delete();

    EventLogger::record(gsGuest($hotel), 'updated');
    selRow(['event_type' => 'reservation.updated', 'is_platform' => false]);
    $this->withHeaders(apiHeaders())->actingAs($super, 'sanctum')->postJson('/api/superadmin/knowledge-base-articles', [
        'title' => 'Tipping', 'content' => 'Not expected.',
    ])->assertCreated();

    expect(KnowledgeBaseArticle::withoutGlobalScopes()->count())->toBe(1)
        ->and(selEntries($this, $super))->toBe([]);
});

it('still reads after its user and its account are deleted', function () {
    $super = imSuperAdmin();
    $account = HotelGroup::create(['name' => 'Gone', 'slug' => 'gone']);
    $actor = User::factory()->role(UserRole::SUPER_ADMIN)->create(['name' => 'Old Hand']);
    DB::table('event_log')->delete();
    selRow([
        'hotel_group_id' => $account->id, 'subject_id' => $account->id, 'subject_name' => 'Gone',
        'actor_type' => $actor->getMorphClass(), 'actor_id' => $actor->id, 'actor_name' => 'Old Hand', 'actor_kind' => 'user',
    ]);
    $actor->delete();
    $account->delete();

    $entry = selEntries($this, $super)[0];

    expect($entry['actor']['name'])->toBe('Old Hand')
        ->and($entry['account'])->toBe(['id' => $account->id, 'name' => 'Gone']);
});

it('keeps a stable order across pages and limits the page size', function () {
    $super = imSuperAdmin();
    $ids = array_map(fn () => selRow(), range(1, 5));

    $paged = [];

    foreach ([1, 2, 3] as $page) {
        array_push($paged, ...array_column(selEntries($this, $super, "?per_page=2&page={$page}"), 'id'));
    }

    expect($paged)->toBe(array_reverse($ids));
    selGet($this, $super, '?per_page=101')->assertStatus(422)->assertJsonValidationErrors('per_page');
});

it('names actions, records and fields in Arabic', function () {
    $super = imSuperAdmin();
    selRow(['event_type' => 'platform.account.suspended', 'changes' => ['name' => ['from' => 'A', 'to' => 'B']]]);

    $entry = selGet($this, $super, '', ['X-Locale' => 'ar'])->assertOk()->json('body.data.0');

    expect(isArabic($entry['labels']['event']))->toBeTrue()
        ->and(isArabic($entry['labels']['fields']['name']))->toBeTrue();
});

it('has an Arabic name for every field a platform event records', function () {
    app()->setLocale('ar');

    // The fields super admins edit, and those written by hand in UserAdministration.
    foreach ([
        'name', 'slug', 'country_code', 'default_currency', 'default_timezone', 'hotel_group_id', 'email', 'phone_number',
        'role', 'group_role', 'staff_role_id', 'team_id', 'hotel_id', 'hotel_ids',
    ] as $field) {
        expect(isArabic(Labels::field($field)))->toBeTrue($field);
    }
});

it('can be neither written nor changed', function () {
    $entry = EventLog::withoutGlobalScopes()->findOrFail(selRow());

    expect(fn () => $entry->update(['reason' => 'x']))->toThrow(RuntimeException::class)
        ->and(fn () => $entry->delete())->toThrow(RuntimeException::class);

    $methods = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->uri(), 'api/superadmin/event-log'))
        ->flatMap(fn ($route) => $route->methods())->unique()->sort()->values()->all();

    expect($methods)->toBe(['GET', 'HEAD']);
});

/*
 * Story 2: filters.
 */

it('finds everything about one account, by the account it belonged to at the time', function () {
    $super = imSuperAdmin();
    [$owner, $account, [$hotel]] = blAccount([1]);
    $subscription = blActivate($account, blPlan('pro'));
    [, $other] = blAccount([1]);
    DB::table('event_log')->delete();

    foreach ([$account, $hotel, $owner, $subscription, $subscription->orders()->firstOrFail(), $other] as $subject) {
        EventLogger::recordPlatform('platform.test.happened', $subject);
    }

    $types = array_column(array_column(selEntries($this, $super, "?account_id={$account->id}"), 'subject'), 'type');

    expect($types)->toEqualCanonicalizing(['hotel-account', 'hotel', 'user', 'subscription', 'order']);

    // The hotel moves; what happened before stays where it was.
    Hotel::query()->whereKey($hotel->id)->update(['hotel_group_id' => $other->id]);
    EventLogger::recordPlatform('platform.hotel.updated', $hotel->fresh());

    expect(selEntries($this, $super, "?account_id={$account->id}"))->toHaveCount(5)
        ->and(selEntries($this, $super, "?account_id={$other->id}"))->toHaveCount(2)
        ->and(selEntries($this, $super, "?subject_type=hotel&subject_id={$hotel->id}"))->toHaveCount(2);
});

it('filters by each parameter, alone and combined', function () {
    $super = imSuperAdmin();
    $user = ['actor_type' => $super->getMorphClass(), 'actor_kind' => 'user'];
    $record = (string) Str::uuid7();
    $a = selRow([...$user, 'actor_id' => $super->id, 'event_type' => 'platform.user.updated', 'subject_type' => $super->getMorphClass(), 'subject_id' => $record]);
    $b = selRow([...$user, 'actor_id' => (string) Str::uuid7(), 'event_type' => 'billing.order_paid', 'occurred_at' => '2026-06-16 23:59:59']);
    $c = selRow(['event_type' => 'billing.expired', 'result' => 'failed', 'occurred_at' => '2026-06-17 00:00:00']);

    $expected = [
        "actor_id={$super->id}" => [$a],
        'actor_kind=user' => [$b, $a],
        'actor_kind=user,system' => [$c, $b, $a],
        'event_type=billing.order_paid' => [$b],
        'event_type=billing.order_paid,billing.expired' => [$c, $b],
        'subject_type=user' => [$a],
        "subject_type=user&subject_id={$record}" => [$a],
        'result=failed' => [$c],
        'from=2026-06-16' => [$c, $b],
        'to=2026-06-16' => [$b, $a],
        'from=2026-06-16&to=2026-06-16' => [$b],
        'actor_kind=user&event_type=billing.order_paid&to=2026-06-16' => [$b],
        // Valid, but nothing has it.
        'event_type=billing.renewed' => [],
        'account_id='.Str::uuid7() => [],
    ];

    foreach ($expected as $query => $ids) {
        expect(selIds($this, $super, $query))->toBe($ids, $query);
    }
});

it('refuses a filter it cannot read, naming it', function (string $query, string $field) {
    selGet($this, imSuperAdmin(), "?{$query}")->assertStatus(422)->assertJsonValidationErrors($field);
})->with([
    ['account_id=12', 'account_id'],
    ['actor_id=12', 'actor_id'],
    ['actor_kind=robot', 'actor_kind.0'],
    ['subject_type=nonsense', 'subject_type'],
    ['subject_type=booking', 'subject_type'],
    ['subject_id=0199a000-0000-7000-8000-000000000000', 'subject_type'],
    ['result=maybe', 'result'],
    ['from=01-06-2026', 'from'],
    ['from=2026-06-02&to=2026-06-01', 'to'],
]);

it('offers the people and actions of the platform log, in the reader\'s language', function () {
    $super = imSuperAdmin();
    $gone = User::factory()->role(UserRole::SUPER_ADMIN)->create();
    DB::table('event_log')->delete();
    selRow(['actor_type' => $super->getMorphClass(), 'actor_id' => $super->id, 'actor_kind' => 'user', 'actor_name' => 'Earlier name']);
    selRow(['actor_type' => $super->getMorphClass(), 'actor_id' => $gone->id, 'actor_kind' => 'user', 'actor_name' => 'Zed Gone', 'event_type' => 'billing.expired']);
    selRow(['event_type' => 'reservation.updated', 'is_platform' => false, 'actor_type' => $super->getMorphClass(), 'actor_id' => (string) Str::uuid7(), 'actor_name' => 'Hotel Staff']);
    $gone->delete();

    $body = selGet($this, $super, '/filters', ['X-Locale' => 'ar'])->assertOk()->json('body');

    expect($body['actors'])->toEqualCanonicalizing([['id' => $super->id, 'name' => $super->name], ['id' => $gone->id, 'name' => 'Zed Gone']])
        ->and($body['actor_kinds'])->toBe(['user', 'system'])
        ->and($body['event_types'])->toBe(['billing.expired', 'platform.account.updated'])
        ->and($body['subject_types'])->toBe(HistorySubjects::platformSlugs())
        ->and($body['results'])->toBe(['succeeded', 'refused', 'failed'])
        ->and(isArabic($body['labels']['event_types']['billing.expired']))->toBeTrue()
        ->and(isArabic($body['labels']['subject_types']['plan']))->toBeTrue();
});

/*
 * Story 3: super admin sign-ins.
 */

it('shows a super admin\'s sign-ins here and in no hotel\'s log', function () {
    $super = imSuperAdmin();
    $admin = cmaAdmin(cmaHotel());
    $super->forceFill(['password' => 'Right-password-1!'])->save();
    $admin->forceFill(['password' => 'Right-password-1!'])->save();
    DB::table('event_log')->delete();

    foreach ([[$super, 'Wrong'], [$super, 'Right-password-1!'], [$admin, 'Right-password-1!']] as [$user, $password]) {
        app('auth')->forgetGuards();
        $this->withHeaders(apiHeaders())->postJson('/api/login', ['email' => $user->email, 'password' => $password]);
    }

    $entries = selEntries($this, $super);
    $hotelLog = cmaRequest($this, $admin, 'GET', '/api/event-log')->assertOk()->json('body.data');

    expect(array_column($entries, 'event_type'))->toEqualCanonicalizing(['user.sign_in_failed', 'user.signed_in'])
        ->and(array_unique(array_column(array_column($entries, 'subject'), 'id')))->toBe([$super->id])
        ->and(array_column(array_column($hotelLog, 'subject'), 'id'))->not->toContain($super->id);
});
