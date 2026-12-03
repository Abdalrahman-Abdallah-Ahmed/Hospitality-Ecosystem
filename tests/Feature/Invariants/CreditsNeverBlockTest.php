<?php

use App\Enums\CreditGrantSource;
use App\Enums\MeterFeature;
use App\Services\Billing\CreditLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Finder\Finder;

/*
| Spec 035, FR-020: credits stop optional AI and nothing else. Non-AI work
| (reservations, stays, bookings, tasks, rooms, housekeeping, imports,
| exports) never reads the credit balance, so it cannot be refused for it.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

/**
 * The only places that read the balance to refuse work: the AI entry point
 * and the hotel-started WhatsApp send. Billing code, which owns and shows the
 * balance, is exempt. Code that only handles the refusal is not a check.
 */
function cnbAllowed(): array
{
    return [
        'app/Support/Ai/AiCostContext.php',
        'app/Services/Proactive/ProactiveGuardrails.php',   // hotel-started WhatsApp sends
    ];
}

it('checks credits only at the AI entry point and the proactive send', function () {
    $offenders = [];

    foreach ((new Finder)->files()->in(base_path('app'))->name('*.php') as $file) {
        $path = str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1));

        if (str_starts_with($path, 'app/Services/Billing/')) {
            continue;
        }

        if (preg_match('/\bCreditBalances\b/', $file->getContents()) && ! in_array($path, cnbAllowed(), true)) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([], 'These files check AI credits outside the AI entry point: '.implode(', ', $offenders));
});

it('keeps non-AI writes working with the balance below zero', function () {
    crRates(['ai_messages' => 5]);
    [$owner, $account, [$hotel]] = blAccount();
    crDrain($account);
    app(CreditLedger::class)->grant($account->id, CreditGrantSource::TOPUP, 1, now()->addYear(), 'topup:cnb');
    crMeter($hotel, MeterFeature::AI_MESSAGES);   // overdraws to -4

    expect(crAvailable($account))->toBeLessThan(0);

    blCall($owner, 'POST', '/api/activity-category', ['name' => 'Tours', 'hotel_id' => $hotel->id])->assertCreated();
    blCall($owner, 'POST', '/api/team', ['name' => 'Front desk', 'hotel_id' => $hotel->id])->assertSuccessful();
    blCall($owner, 'GET', '/api/reservation')->assertOk();
    blCall($owner, 'GET', '/api/reservation/export?format=csv')->assertSuccessful();
});
