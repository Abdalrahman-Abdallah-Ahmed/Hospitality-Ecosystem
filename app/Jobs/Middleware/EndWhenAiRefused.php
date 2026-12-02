<?php

namespace App\Jobs\Middleware;

use App\Exceptions\AiRefusedException;
use Closure;
use Illuminate\Support\Facades\Log;

/**
 * Ends a job whose AI call was refused before reaching a provider (the spend
 * ceiling, a read-only subscription; spec 034), instead of failing it.
 * Retrying would only be refused again, and a failed job would raise an alert
 * for something working as intended.
 *
 * A job that must react to a refusal (a status to set, a reply to send)
 * catches AiRefusedException itself, before this ever sees it.
 */
class EndWhenAiRefused
{
    public function handle(object $job, Closure $next): void
    {
        try {
            $next($job);
        } catch (AiRefusedException $e) {
            Log::info('job.ai_refused', ['job' => $job::class, 'reason' => $e->reason()]);
        }
    }
}
