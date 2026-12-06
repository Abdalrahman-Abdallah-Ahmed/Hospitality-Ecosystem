<?php

use App\Enums\NotificationKind;
use App\Jobs\PruneNotificationsJob;
use App\Models\NotificationReceipt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

/*
| Spec 037, FR-012a: in-app notifications and their receipts are deleted 90
| days after they were created, read or not.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

it('deletes notifications and receipts older than 90 days and keeps the rest', function () {
    [$owner] = blAccount();
    $notice = fn (int $daysAgo, bool $read) => $owner->notifications()->create([
        'id' => (string) Str::uuid(),
        'type' => 'task.assigned',
        'data' => ['title' => 'T', 'body' => 'B'],
        'read_at' => $read ? now() : null,
        'created_at' => now()->subDays($daysAgo),
        'updated_at' => now()->subDays($daysAgo),
    ])->id;
    $receipt = fn (int $daysAgo) => NotificationReceipt::create([
        'kind' => NotificationKind::TASK_ASSIGNED,
        'subject' => 'task:'.Str::uuid(),
        'user_id' => $owner->id,
        'created_at' => now()->subDays($daysAgo),
    ])->id;

    $notice(91, true);
    $notice(91, false);
    $recent = $notice(89, false);
    $receipt(91);
    $recentReceipt = $receipt(89);

    (new PruneNotificationsJob)->handle();

    expect($owner->notifications()->pluck('id')->all())->toBe([$recent])
        ->and(NotificationReceipt::pluck('id')->all())->toBe([$recentReceipt]);
});
