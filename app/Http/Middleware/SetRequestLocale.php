<?php

namespace App\Http\Middleware;

use App\Support\Localization\Locale;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The language of the request (spec 053): what the screen is showing, sent as
 * X-Locale. Without it the answer is English, as it always was.
 *
 * Global, so a refusal made before anyone signs in is in the right language
 * too. It is set at the start of every request and never reset at the end: a
 * streamed file is written after the middleware has returned.
 */
class SetRequestLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale(Locale::fromHeader($request->header('X-Locale')));

        return $next($request);
    }
}
