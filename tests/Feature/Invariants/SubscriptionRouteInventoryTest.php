<?php

use App\Http\Middleware\EnsureSubscriptionActive;
use App\Http\Middleware\UseChosenHotel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

/*
| Spec 034 (research R2): a write route that misses the subscription check would
| let a read-only (expired) account keep working through it. Fails by route
| name. A route that must work while read-only opts out and is listed here.
*/

it('has the subscription check on every hotel write route, apart from those named', function () {
    $exempt = [
        'POST api/logout',
        'POST api/subscription/plan',
        'POST api/reservation/{reservation}/voucher',
        // Marking one's own notifications read changes no hotel data (spec 035).
        'POST api/notifications/read-all',
        'POST api/notifications/{notification}/read',
        // Choosing which notices also email oneself (spec 037).
        'PUT api/notification-preferences',
        // One's own language and quiet hours (spec 039).
        'PATCH api/settings/me',
        // One's own password, sessions and two-factor (spec 039, FR-042).
        'PUT api/user/password',
        'DELETE api/user/sessions',
        'DELETE api/user/sessions/{session}',
        'POST api/user/two-factor',
        'POST api/user/two-factor/confirm',
        'POST api/user/two-factor/recovery-codes',
        'DELETE api/user/two-factor',
        // Paying works in every state, so a read-only account can pay its way back (spec 036, FR-011).
        'POST api/subscription/orders/{order}/pay',
    ];
    $missing = [];
    $stale = [];
    $checked = 0;

    foreach (Route::getRoutes()->getRoutes() as $route) {
        $middleware = $route->gatherMiddleware();

        if (! in_array('auth:sanctum', $middleware, true) || in_array('super_admin', $middleware, true)) {
            continue;
        }

        $applies = in_array('subscription_active', $middleware, true)
            && ! in_array('subscription_active', $route->excludedMiddleware(), true);

        foreach (array_diff($route->methods(), ['GET', 'HEAD']) as $method) {
            $name = $method.' '.$route->uri();

            if (in_array($name, $exempt, true)) {
                if ($applies) {
                    $stale[] = $name;
                }

                continue;
            }

            $checked++;

            if (! $applies) {
                $missing[] = $name;
            }
        }
    }

    expect($missing)->toBe([])
        ->and($stale)->toBe([])
        ->and($checked)->toBeGreaterThan(50);
});

it('runs the check before a record in the URL is looked up, once the hotel is chosen', function () {
    $priority = app(Kernel::class)->getMiddlewarePriority();

    expect(array_search(EnsureSubscriptionActive::class, $priority, true))
        ->toBeLessThan(array_search(SubstituteBindings::class, $priority, true))
        ->toBeGreaterThan(array_search(UseChosenHotel::class, $priority, true));
});
