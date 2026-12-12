<?php

use App\Evals\EvalEnvironment;
use App\Evals\EvalRefusedException;
use Illuminate\Support\Facades\File;

/*
| Spec 040, FR-002 and quickstart Q9: an evaluation never runs in production
| and never on a database it may not wipe. Nothing here reaches migrate:fresh.
*/

afterEach(function () {
    app()->detectEnvironment(fn () => 'testing');
});

function egRefusal(callable $callback): ?string
{
    try {
        $callback();
    } catch (EvalRefusedException $e) {
        return $e->getMessage();
    }

    return null;
}

it('refuses in production', function () {
    app()->detectEnvironment(fn () => 'production');
    config(['database.connections.eval.database' => 'Hospitality_Ecosystem_eval']);

    expect(egRefusal(fn () => (new EvalEnvironment)->assertSafe()))->toBe('Evaluations never run in production.');
});

it('refuses a database whose name does not end in _eval', function () {
    config(['database.connections.eval.database' => 'foo']);

    expect(egRefusal(fn () => (new EvalEnvironment)->assertSafe()))
        ->toBe('Refusing to run on "foo": the database name must end in _eval.');
});

it('refuses the database the app normally uses', function () {
    config([
        'database.connections.pgsql.database' => 'shared_eval',
        'database.connections.eval.database' => 'shared_eval',
    ]);

    expect(egRefusal(fn () => (new EvalEnvironment)->assertSafe()))
        ->toBe('Refusing to run on "shared_eval": it is the default database.');
});

it('refuses the database the test suite uses, read from phpunit.xml', function () {
    $file = storage_path('framework/testing/phpunit-eval-guard.xml');
    File::ensureDirectoryExists(dirname($file));
    file_put_contents($file, '<phpunit><php><env name="DB_PASSWORD" value="secret"/><env name="DB_DATABASE" value="suite_eval" force="true"/></php></phpunit>');
    config(['database.connections.eval.database' => 'suite_eval']);

    try {
        $message = egRefusal(fn () => (new EvalEnvironment($file))->assertSafe());
    } finally {
        File::delete($file);
    }

    expect($message)->toBe('Refusing to run on "suite_eval": it is the testing database.')
        ->and($message)->not->toContain('secret');
});

it('refuses when the testing database cannot be read', function () {
    config(['database.connections.eval.database' => 'Hospitality_Ecosystem_eval']);

    expect(egRefusal(fn () => (new EvalEnvironment(storage_path('framework/testing/missing.xml')))->assertSafe()))
        ->toBe('Cannot read the testing database name from phpunit.xml.');
});

it('accepts a dedicated _eval database', function () {
    config(['database.connections.eval.database' => 'Hospitality_Ecosystem_eval']);

    expect(egRefusal(fn () => (new EvalEnvironment)->assertSafe()))->toBeNull();
});

it('makes eval:run exit 2 with the reason when a guard refuses', function () {
    config(['database.connections.eval.database' => 'foo']);

    $this->artisan('eval:run')
        ->expectsOutputToContain('Refusing to run on "foo": the database name must end in _eval.')
        ->assertExitCode(2);
});
