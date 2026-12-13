<?php

namespace Shekel\ShekelLib\Testing;

use Closure;
use Illuminate\Http\Request;

/**
 * Global HTTP middleware, prepended (outermost) by TestingModeServiceProvider only when testing mode is
 * enabled on staging. Starts every request from a clean state, activates on a valid X-Shekel-Testing
 * header and resets in finally around the rest of the pipeline, so state never outlives the request even
 * when downstream throws or terminate() is skipped. terminate() resets again as a fallback.
 */
class DetectTestingMode
{
    public function handle(Request $request, Closure $next)
    {
        TestingMode::reset();
        TestingMode::activate($request->header(TestingMode::HEADER));

        try {
            return $next($request);
        } finally {
            TestingMode::reset();
        }
    }

    public function terminate($request, $response): void
    {
        TestingMode::reset();
    }
}
