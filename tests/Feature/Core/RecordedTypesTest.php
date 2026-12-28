<?php

use App\Models\CreditRateSet;
use App\Models\ExchangeRate;
use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Models\HotelSetup;
use App\Models\KnowledgeIndexRebuild;
use App\Models\Order;
use App\Models\Plan;
use App\Models\PlanVersion;
use App\Models\Subscription;
use App\Models\TopupPack;
use App\Models\User;
use App\Models\VoucherEmailRequest;
use App\Support\Audit\HistorySubjects;

/*
 * Spec 050: every record type the log holds has a slug, or the log could not
 * name or filter it.
 */

it('has a slug for every recorded record type', function () {
    $audited = collect(recordedModels());

    // Subjects given to EventLogger::record() by hand.
    $recordedByHand = [Hotel::class, User::class, HotelGroup::class, HotelSetup::class, KnowledgeIndexRebuild::class, VoucherEmailRequest::class];

    $missing = $audited->merge($recordedByHand)
        ->filter(fn (string $class) => HistorySubjects::slugFor((new $class)->getMorphClass()) === null)
        ->values()
        ->all();

    expect($audited->count())->toBeGreaterThan(15)->and($missing)->toBe([]);
});

it('has a slug for every platform record type, and offers none of its own to a hotel', function () {
    // Subjects given to EventLogger::recordPlatform() (spec 054).
    $recorded = [
        HotelGroup::class, Hotel::class, User::class, Plan::class, PlanVersion::class, Subscription::class,
        Order::class, CreditRateSet::class, TopupPack::class, ExchangeRate::class,
    ];
    $slugs = array_map(fn (string $class) => HistorySubjects::slugFor((new $class)->getMorphClass()), $recorded);

    expect($slugs)->toEqualCanonicalizing(HistorySubjects::platformSlugs())
        ->and(array_values(array_intersect($slugs, HistorySubjects::slugs())))->toEqualCanonicalizing(['hotel-account', 'hotel', 'user']);
});
