<?php

use App\Enums\ImportStatus;
use App\Enums\Permission;
use App\Models\ReservationImport;
use App\Models\User;
use App\Notifications\ReservationImportNotification;
use App\Support\Import\Reservations\ReservationImportCompleter;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/*
| Spec 037, N4 and N9: the uploader hears how their import ended.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

/** @return array{0: User, 1: ReservationImport} */
function rinImport(): array
{
    [$hotel] = fdHotel(1);
    $uploader = fdEmployee($hotel, [Permission::RESERVATIONS_IMPORT]);
    $import = ReservationImport::create([
        'hotel_id' => $hotel->id,
        'uploaded_by' => $uploader->id,
        'file_name' => 'march.csv',
        'status' => ImportStatus::RUNNING,
        'date_order' => 'day_first',
    ]);

    return [$uploader, $import];
}

function rinFinish(ReservationImport $import, ?string $failure = null): void
{
    TenantContext::runForHotel($import->hotel_id, fn () => $failure !== null
        ? app(ReservationImportCompleter::class)->fail($import, $failure)
        : app(ReservationImportCompleter::class)->complete($import));
}

it('tells the uploader once that the import failed, by email and in the inbox', function () {
    [$uploader, $import] = rinImport();

    rinFinish($import, 'The file has no header row.');
    rinFinish($import->fresh(), 'The file has no header row.');

    Notification::assertSentToTimes($uploader, ReservationImportNotification::class, 1);
    Notification::assertSentTo($uploader, ReservationImportNotification::class, function (ReservationImportNotification $n, array $channels) use ($uploader) {
        $stored = $n->toArray($uploader);

        return $channels === ['database', 'mail']
            && $n->databaseType($uploader) === 'import.failed'
            && $stored['failure_reason'] === 'The file has no header row.'
            && str_contains($stored['body'], 'march.csv');
    });
});

it('tells nobody when the uploader no longer reaches the hotel', function () {
    [$uploader, $import] = rinImport();
    [$elsewhere] = fdHotel(1);
    $uploader->update(['hotel_id' => $elsewhere->id]);

    rinFinish($import, 'Stopped.');

    Notification::assertNothingSent();
});

it('tells the uploader in the inbox only that the import finished, with the counts', function () {
    [$uploader, $import] = rinImport();

    rinFinish($import);

    Notification::assertSentTo($uploader, ReservationImportNotification::class, function (ReservationImportNotification $n, array $channels) use ($uploader) {
        return $channels === ['database']
            && $n->databaseType($uploader) === 'import.completed'
            && array_keys($n->toArray($uploader)['counts']) === ['imported', 'skipped', 'duplicate', 'invalid', 'unresolved'];
    });
});

it('logs, without throwing, a notice that could not be delivered', function () {
    [, $import] = rinImport();
    $import->forceFill(['status' => ImportStatus::FAILED, 'failure_reason' => 'Bad file'])->save();
    Log::spy();

    (new ReservationImportNotification($import))->failed(new RuntimeException('SMTP down'));

    Log::shouldHaveReceived('warning')->with('A notification could not be delivered.', ['kind' => 'import.failed', 'exception' => RuntimeException::class]);
});
