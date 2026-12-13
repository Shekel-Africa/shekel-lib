<?php

namespace Shekel\ShekelLib\Testing;

use Closure;
use Illuminate\Http\Request;

/**
 * Global HTTP middleware (pushed by TestingModeServiceProvider only when testing mode is enabled on
 * staging). Starts every request from a clean state, activates on a valid X-Shekel-Testing header and
 * resets again in terminate(), so state never leaks into the next request of a long-lived worker.
 */
class DetectTestingMode
{
    public function handle(Request $request, Closure $next)
    {
        TestingMode::reset();
        TestingMode::activate($request->header(TestingMode::HEADER));

        return $next($request);
    }

    public function terminate($request, $response): void
    {
        TestingMode::reset();
    }
}
