<?php

use App\Models\Concerns\RecordsEvents;
use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Models\HotelSetup;
use App\Models\KnowledgeIndexRebuild;
use App\Models\User;
use App\Models\VoucherEmailRequest;
use App\Support\Audit\HistorySubjects;
use Illuminate\Support\Facades\File;

/*
 * Spec 050: every record type the log holds has a slug, or the log could not
 * name or filter it.
 */

it('has a slug for every recorded record type', function () {
    $audited = collect(File::files(app_path('Models')))
        ->map(fn ($file) => 'App\\Models\\'.$file->getFilenameWithoutExtension())
        ->filter(fn (string $class) => class_exists($class) && in_array(RecordsEvents::class, class_uses_recursive($class), true));

    // Subjects given to EventLogger::record() by hand.
    $recordedByHand = [Hotel::class, User::class, HotelGroup::class, HotelSetup::class, KnowledgeIndexRebuild::class, VoucherEmailRequest::class];

    $missing = $audited->merge($recordedByHand)
        ->filter(fn (string $class) => HistorySubjects::slugFor((new $class)->getMorphClass()) === null)
        ->values()
        ->all();

    expect($audited->count())->toBeGreaterThan(15)->and($missing)->toBe([]);
});
