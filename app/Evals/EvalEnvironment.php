<?php

namespace App\Evals;

use App\Evals\Capture\CapturingWhatsApp;
use App\Services\WhatsAppMessageService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Sentry\SentrySdk;
use Sentry\State\Hub;

/**
 * Where an evaluation runs, and what it may touch (spec 040, research R2).
 *
 * Every case writes records and is then rolled back, so the database must be
 * a throwaway one: its name must end in _eval, and it may never be the
 * database the app normally uses or the one the test suite uses. The name is
 * read from the connection itself, not from .env, because a terminal that
 * exports DB_DATABASE once pointed a run at the dev database.
 *
 * Nothing leaves the machine but model calls: queued jobs, notifications,
 * mail and WhatsApp messages are captured instead of sent, and errors are not
 * sent to Sentry.
 */
class EvalEnvironment
{
    public const CONNECTION = 'eval';

    private const SUFFIX = '_eval';

    /**
     * @param  string|null  $phpunitFile  where the test suite's database is named; phpunit.xml by default
     */
    public function __construct(private readonly ?string $phpunitFile = null) {}

    /**
     * Check the guards, switch to the eval database, rebuild it, and capture
     * everything that would leave the machine.
     *
     * @throws EvalRefusedException
     */
    public function enter(): void
    {
        $this->assertSafe();

        config(['database.default' => self::CONNECTION, 'cache.default' => 'array']);
        DB::purge(self::CONNECTION);
        DB::setDefaultConnection(self::CONNECTION);
        Cache::setDefaultDriver('array');

        Artisan::call('migrate:fresh', ['--database' => self::CONNECTION, '--force' => true]);

        $this->captureOutbound();
    }

    /**
     * The guards alone, without touching any database: production, the eval
     * database's name, and that it is neither the app's nor the tests' one.
     *
     * @throws EvalRefusedException
     */
    public function assertSafe(): void
    {
        if (app()->environment('production')) {
            throw new EvalRefusedException('Evaluations never run in production.');
        }

        $name = (string) config('database.connections.'.self::CONNECTION.'.database');

        if (! str_ends_with($name, self::SUFFIX)) {
            throw new EvalRefusedException("Refusing to run on \"{$name}\": the database name must end in _eval.");
        }

        $default = (string) config('database.default');

        if ($default !== self::CONNECTION && $name === (string) config("database.connections.{$default}.database")) {
            throw new EvalRefusedException("Refusing to run on \"{$name}\": it is the default database.");
        }

        if ($name === $this->testingDatabase()) {
            throw new EvalRefusedException("Refusing to run on \"{$name}\": it is the testing database.");
        }
    }

    /**
     * Capture what a turn sends instead of sending it. Queued follow-up work
     * (memory extraction, notices, knowledge sync) would call models or reach
     * people; the fakes record it so a case can check it.
     */
    public function captureOutbound(): CapturingWhatsApp
    {
        Queue::fake();
        Notification::fake();
        Mail::fake();

        // Errors are not sent to Sentry: a hub with no client drops them. An
        // eval reports failed model calls on purpose, with fixture guest text.
        config(['sentry.dsn' => null]);
        SentrySdk::setCurrentHub(new Hub);
        app()->instance('sentry', SentrySdk::getCurrentHub());

        $whatsApp = new CapturingWhatsApp;
        app()->instance(WhatsAppMessageService::class, $whatsApp);

        return $whatsApp;
    }

    /**
     * The database phpunit.xml forces for the test suite. Only that one value
     * is read from the file: it also holds local credentials, which are never
     * printed, logged or kept.
     *
     * @throws EvalRefusedException
     */
    private function testingDatabase(): string
    {
        $file = $this->phpunitFile ?? base_path('phpunit.xml');
        $xml = is_file($file) ? simplexml_load_file($file) : false;

        foreach ($xml ? $xml->xpath('//php/env[@name="DB_DATABASE"]') : [] as $env) {
            $value = (string) $env['value'];

            if ($value !== '') {
                return $value;
            }
        }

        throw new EvalRefusedException('Cannot read the testing database name from phpunit.xml.');
    }
}
