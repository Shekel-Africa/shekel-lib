<?php

namespace Shekel\ShekelLib\Testing;

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

/**
 * Registered by ShekelServiceProvider for staging testing mode (S20-4677).
 * Redaction is always registered. Middleware and listeners are registered when TestingMode::enabled().
 * The malformed digest warning uses the same TestingMode::ENVIRONMENTS allow-list.
 */
class TestingModeServiceProvider extends ServiceProvider
{
    private static bool $sentryProcessorAdded = false;
    private static bool $telescopeFilterAdded = false;

    public function register()
    {
        $this->mergeConfigFrom(__DIR__.'/../../resources/config/shekel-testing-mode.php', TestingMode::CONFIG_KEY);
    }

    public function boot()
    {
        $this->registerRedaction();

        if (config(TestingMode::CONFIG_KEY.'.enabled') === true
            && in_array(config('app.env'), TestingMode::ENVIRONMENTS, true)
            && TestingMode::digestMalformed()) {
            Log::warning('Shekel testing mode is off: TESTING_MODE_TOKEN_SHA256 must be exactly 64 lowercase hex characters');
        }

        if (!TestingMode::enabled()) {
            return;
        }

        Log::warning('Shekel testing mode is enabled on this service: requests with a valid testing header get BCC copies and test-only behaviour');

        if ($this->app->bound(HttpKernel::class)) {
            $kernel = $this->app->make(HttpKernel::class);
            if (method_exists($kernel, 'hasMiddleware') && !$kernel->hasMiddleware(DetectTestingMode::class)) {
                // Outermost, so an earlier global middleware that short-circuits cannot see a stale state.
                $kernel->prependMiddleware(DetectTestingMode::class);
            }
        }

        Event::listen(MessageSending::class, [AddTestingBcc::class, 'handle']);

        // Top-level async job boundaries: every job in a worker starts and ends with the mode off;
        // RestoreTestingMode then activates from the job's own payload. Sync jobs are skipped so a job
        // dispatched synchronously inside a testing request keeps the request's state.
        Event::listen(
            [JobProcessing::class, JobProcessed::class, JobFailed::class, JobExceptionOccurred::class],
            static function ($event) {
                if (!$event->job instanceof SyncJob) {
                    TestingMode::reset();
                }
            }
        );
    }

    /**
     * Always on (whether or not testing mode is enabled): keeps the header and cookie out of error reports.
     */
    private function registerRedaction(): void
    {
        // Global and static in Sentry: add it once per process.
        if (!self::$sentryProcessorAdded && class_exists(\Sentry\State\Scope::class)
            && method_exists(\Sentry\State\Scope::class, 'addGlobalEventProcessor')) {
            \Sentry\State\Scope::addGlobalEventProcessor([TestingModeRedaction::class, 'sentryEventProcessor']);
            self::$sentryProcessorAdded = true;
        }
        if (class_exists(\Laravel\Telescope\Telescope::class) && method_exists(\Laravel\Telescope\Telescope::class, 'hideRequestHeaders')) {
            \Laravel\Telescope\Telescope::hideRequestHeaders([strtolower(TestingMode::HEADER)]);
            // Telescope has no cookie hiding; a filter (append-only, always true) scrubs the Cookie header.
            if (!self::$telescopeFilterAdded && method_exists(\Laravel\Telescope\Telescope::class, 'filter')) {
                \Laravel\Telescope\Telescope::filter(\Closure::fromCallable([TestingModeRedaction::class, 'telescopeEntry']));
                self::$telescopeFilterAdded = true;
            }
        }
    }
}
