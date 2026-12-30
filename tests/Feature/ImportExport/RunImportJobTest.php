<?php

use App\Jobs\Middleware\SkipIfHotelSuspended;
use App\Jobs\RunImportJob;
use App\Models\Hotel;
use App\Models\ImportUpload;
use App\Models\Room;
use App\Models\User;
use App\Services\Billing\PlanLimits;
use App\Services\Imports\ImportRunner;
use App\Support\Import\Kinds\CheckedRows;
use App\Support\Import\Kinds\RoomImport;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Storage::fake('local');
});

/** An upload of two new rooms waiting in the queue, and who sent it. */
function runImportQueued(): array
{
    $hotel = avHotel();
    avType($hotel, 'Double');
    $admin = adminOfHotel($hotel);
    Queue::fake();
    $response = iuRun($admin, 'rooms', imCsv(['room', 'type'], [['1', 'Double'], ['2', 'Double']]))->assertAccepted()->assertJsonPath('body.status', 'queued');

    return [ImportUpload::withoutGlobalScopes()->findOrFail($response->json('body.id')), $admin, $response->json('body.screen')];
}

function runImportRun(ImportUpload $upload): ImportUpload
{
    (new RunImportJob($upload->id))->handle(app(ImportRunner::class));

    return $upload->refresh();
}

function runImportCount(): int
{
    return Room::withoutGlobalScopes()->count();
}

it('starts one import however often it is asked for', function () {
    [$upload, $admin, $screen] = runImportQueued();
    $uri = "/api/imports/{$upload->id}";

    foreach (['queued', 'running'] as $status) {
        ImportUpload::withoutGlobalScopes()->whereKey($upload->id)->update(['status' => $status]);
        fdPost($this, $admin, "{$uri}/import", iuOptions($screen))->assertConflict()->assertJsonPath('body.reason', 'import_running');
        fdPost($this, $admin, "{$uri}/check", iuOptions($screen))->assertConflict();
        $this->withHeaders(apiHeaders())->actingAs($admin, 'sanctum')->deleteJson($uri)->assertConflict();
    }
    Queue::assertPushedTimes(RunImportJob::class, 1);

    expect(runImportRun($upload)->status->value)->toBe('imported')->and(runImportCount())->toBe(2);
    fdPost($this, $admin, "{$uri}/import", iuOptions($screen))->assertConflict()->assertJsonPath('body.reason', 'already_imported');
});

it('saves once when the job runs twice, and deletes the file but keeps the result', function () {
    [$upload] = runImportQueued();
    runImportRun($upload);
    runImportRun($upload);

    expect(runImportCount())->toBe(2)
        ->and($upload->result['added'])->toBe(2)
        ->and($upload->file_path)->toBeNull()
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('finishes an import whose worker died while it was running', function () {
    [$upload] = runImportQueued();
    ImportUpload::withoutGlobalScopes()->whereKey($upload->id)->update(['status' => 'running']);

    expect(runImportRun($upload)->status->value)->toBe('imported')->and(runImportCount())->toBe(2);
});

it('saves nothing when writing fails, and can then be tried again', function () {
    [$upload, $admin, $screen] = runImportQueued();
    $saved = 0;
    Room::created(function () use (&$saved) {
        if (++$saved === 2) {
            throw new RuntimeException('Disk full');
        }
    });

    expect(fn () => runImportRun($upload))->toThrow(RuntimeException::class)->and(runImportCount())->toBe(0);
    (new RunImportJob($upload->id))->failed(new RuntimeException('Disk full'));

    expect($upload->refresh()->status->value)->toBe('failed')
        ->and($upload->result['errors'][0]['message'])->toContain('Nothing was saved')->not->toContain('Disk full');

    fdPost($this, $admin, "/api/imports/{$upload->id}/import", iuOptions($screen))->assertAccepted()->assertJsonPath('body.status', 'queued');
    expect(runImportRun($upload)->status->value)->toBe('imported')->and(runImportCount())->toBe(2);
});

it('checks the file again itself', function () {
    [$upload, $admin] = runImportQueued();
    $admin->hotel->roomTypes()->withoutGlobalScopes()->first()->delete();

    expect(runImportRun($upload)->status->value)->toBe('failed')->and($upload->result['unknown_names'][0]['rows'])->toBe(2)->and(runImportCount())->toBe(0);
});

it('reports a record someone else added at that moment', function () {
    [$upload] = runImportQueued();
    $this->app->bind(RoomImport::class, fn () => new class(app(PlanLimits::class)) extends RoomImport
    {
        public function write(Hotel $hotel, User $user, CheckedRows $rows): array
        {
            // The same number, saved by hand after the check.
            $rows->writes[0]->replicate()->save();

            return parent::write($hotel, $user, $rows);
        }
    });

    expect(runImportRun($upload)->status->value)->toBe('failed')
        ->and($upload->result['errors'][0]['message'])->toContain('Someone else')
        ->and(runImportCount())->toBe(0);
});

it('does nothing for a suspended hotel, and says so', function () {
    [$upload, $admin] = runImportQueued();
    $admin->hotel->forceFill(['suspended_at' => now()])->save();

    $job = new RunImportJob($upload->id);
    (new SkipIfHotelSuspended)->handle($job, fn () => test()->fail('The job ran.'));

    expect($upload->refresh()->status->value)->toBe('failed')->and($upload->result['errors'][0]['message'])->toContain('suspended')->and(runImportCount())->toBe(0);
});

it('does not import in the name of someone whose account is gone', function () {
    [$upload] = runImportQueued();
    ImportUpload::withoutGlobalScopes()->whereKey($upload->id)->update(['imported_by' => null]);

    expect(runImportRun($upload)->status->value)->toBe('failed')->and(runImportCount())->toBe(0);
});

it('waits for another import of the same kind in the hotel', function () {
    [$upload] = runImportQueued();
    config(['database.connections.pgsql_b' => config('database.connections.pgsql')]);
    $b = DB::connection('pgsql_b');
    $b->beginTransaction();
    $b->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["import:rooms:{$upload->hotel_id}"]);

    // Inside a savepoint, so the refused lock does not end the test's transaction.
    expect(fn () => DB::transaction(function () use ($upload) {
        DB::statement("SET LOCAL lock_timeout = '300ms'");
        runImportRun($upload);
    }))->toThrow(QueryException::class, 'lock timeout')->and(runImportCount())->toBe(0);

    $b->rollBack();
    expect(runImportRun($upload)->status->value)->toBe('imported')->and(runImportCount())->toBe(2);
});
