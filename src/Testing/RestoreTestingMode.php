<?php

namespace Shekel\ShekelLib\Testing;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * Job middleware paired with CapturesTestingMode. Activates the captured token (if it still matches
 * the configured digest) before handle() and resets in finally, failures included. A job without a
 * captured token runs with testing mode off, whatever an earlier job left behind.
 *
 * In a worker, TestingModeServiceProvider resets the mode at every async job boundary (JobProcessing,
 * JobProcessed, JobFailed, JobExceptionOccurred), so the state here comes only from the job payload and
 * "the state from before" is always off. Putting the previous state back only matters for nested or
 * sync execution, e.g. a sync dispatch inside a testing request, which stays testing.
 */
class RestoreTestingMode
{
    public function handle($job, $next)
    {
        $previous = TestingMode::token();
        TestingMode::reset();
        TestingMode::activate($this->decrypt($job->testingModeToken ?? null));

        try {
            return $next($job);
        } finally {
            TestingMode::reset();
            if ($previous !== null) {
                TestingMode::activate($previous);
            }
        }
    }

    private function decrypt($ciphertext): ?string
    {
        if (!is_string($ciphertext) || $ciphertext === '') {
            return null;
        }
        try {
            return Crypt::decryptString($ciphertext);
        } catch (DecryptException $e) {
            Log::warning('Testing mode: a job carried an undecryptable token; running with testing mode off');

            return null;
        }
    }
}
