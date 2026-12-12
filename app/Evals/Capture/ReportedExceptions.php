<?php

namespace App\Evals\Capture;

use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Throwable;

/**
 * The exceptions code reports while a callback runs (spec 040). The WhatsApp
 * job catches a failed model call, reports it and sends a fallback reply; an
 * evaluation needs that exception to tell a broken call from a bad answer.
 * Every report still reaches the real handler.
 */
final class ReportedExceptions implements ExceptionHandler
{
    /** @var list<Throwable> */
    private array $reported = [];

    private function __construct(private readonly ExceptionHandler $handler) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return array{0: T, 1: list<Throwable>}
     */
    public static function during(Closure $callback): array
    {
        $original = app(ExceptionHandler::class);
        $recorder = new self($original);
        app()->instance(ExceptionHandler::class, $recorder);

        try {
            return [$callback(), $recorder->reported];
        } finally {
            app()->instance(ExceptionHandler::class, $original);
        }
    }

    public function report(Throwable $e): void
    {
        $this->reported[] = $e;
        $this->handler->report($e);
    }

    public function shouldReport(Throwable $e): bool
    {
        return $this->handler->shouldReport($e);
    }

    public function render($request, Throwable $e)
    {
        return $this->handler->render($request, $e);
    }

    public function renderForConsole($output, Throwable $e): void
    {
        $this->handler->renderForConsole($output, $e);
    }
}
