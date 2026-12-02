<?php

use App\Enums\UserRole;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Models\EventLog;
use App\Models\User;
use App\Services\Billing\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 034, FR-030: every subscription change writes one platform event naming
| its actor: the owner, a super admin, or the system.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

/** Who wrote each event of a type: a user's id, or "system". */
function saEvents(string $type): array
{
    return EventLog::query()->where('event_type', $type)->get(['actor_id'])->map(fn ($row) => $row->actor_id ?? 'system')->all();
}

it('names the actor of each subscription change', function () {
    $superAdmin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
    $asSuperAdmin = fn () => $this->withHeaders(apiHeaders())->actingAs($superAdmin, 'sanctum');
    [$owner, $account] = blAccount();
    expect(saEvents('billing.trial_started'))->toBe(['system']);
    $sa = $superAdmin->id;
    $me = $owner->id;

    $asSuperAdmin()->postJson("/api/superadmin/accounts/{$account->id}/subscription/extend-trial", ['ends_at' => now()->addDays(20)->toIso8601String(), 'reason' => 'x'])->assertOk();
    $asSuperAdmin()->putJson("/api/superadmin/accounts/{$account->id}/subscription/trial-hotel-limit", ['limit' => 2, 'reason' => 'x'])->assertOk();
    app('auth')->forgetGuards();

    $starter = blPlan('starter', [100_000, 1, 1]);
    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => $starter->plan_id])->assertCreated();
    $order = $account->subscription->fresh()->pendingOrder;
    app('auth')->forgetGuards();
    $asSuperAdmin()->postJson("/api/superadmin/orders/{$order->id}/mark-paid", ['reference' => 'r'])->assertOk();
    app('auth')->forgetGuards();

    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => blPlan('pro', [200_000, 1, 1])->plan_id])->assertOk();
    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => $starter->plan_id])->assertStatus(202);
    blCall($owner, 'POST', '/api/subscription/cancel')->assertOk();
    blCall($owner, 'POST', '/api/subscription/resume')->assertOk();
    app('auth')->forgetGuards();

    $asSuperAdmin()->putJson("/api/superadmin/accounts/{$account->id}/subscription/custom-terms", ['included_credits' => 9, 'reason' => 'x'])->assertOk();
    app('auth')->forgetGuards();

    $this->travelTo($account->subscription->fresh()->currentPeriod->ends_at->copy()->addMinute());
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));

    expect(saEvents('billing.trial_extended'))->toBe([$sa])
        ->and(saEvents('billing.trial_hotel_limit_changed'))->toBe([$sa])
        ->and(saEvents('billing.plan_chosen'))->toBe([$me])
        ->and(saEvents('billing.order_paid'))->toBe([$sa])
        ->and(saEvents('billing.activated'))->toBe([$sa])
        ->and(saEvents('billing.upgraded'))->toBe([$me])
        ->and(saEvents('billing.change_scheduled'))->toBe([$me])
        ->and(saEvents('billing.cancelled'))->toBe([$me])
        ->and(saEvents('billing.resumed'))->toBe([$me])
        ->and(saEvents('billing.custom_terms_set'))->toBe([$sa])
        ->and(saEvents('billing.renewed'))->toBe(['system']);
});
