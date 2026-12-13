<?php

namespace Shekel\ShekelLib\Tests\Testing;

use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Request;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Shekel\ShekelLib\Tests\Support\MemoryQueue;
use Shekel\ShekelLib\Tests\Support\MemoryQueueConnector;
use Shekel\ShekelLib\Services\v3\CarService;
use Shekel\ShekelLib\Testing\CapturesTestingMode;
use Shekel\ShekelLib\Testing\DetectTestingMode;
use Shekel\ShekelLib\Testing\RestoreTestingMode;
use Shekel\ShekelLib\Testing\TestingMode;

class TestingModeBoundaryTest extends TestingModeTestCase
{
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('queue.connections.async', ['driver' => 'memory']);
    }

    protected function defineRoutes($router)
    {
        $router->get('/boom', function () {
            throw new \RuntimeException('downstream failure');
        });
    }

    // 1. Detection at the outer request boundary.

    public function test_detection_is_the_first_global_middleware(): void
    {
        $kernel = $this->app->make(Kernel::class);
        $property = new \ReflectionProperty($kernel, 'middleware');
        $property->setAccessible(true);

        $this->assertSame(DetectTestingMode::class, $property->getValue($kernel)[0]);
    }

    public function test_state_is_reset_even_when_downstream_throws_and_terminate_never_runs(): void
    {
        $kernel = $this->app->make(Kernel::class);
        // Registered after boot, so it runs before or after detection depending on where detection sits.
        $kernel->prependMiddleware(ShortCircuitProbe::class);

        // No terminate() on purpose: the case where it is skipped.
        $kernel->handle($this->request('/boom', [TestingMode::HEADER => self::TOKEN]));
        $this->assertFalse(TestingMode::active());

        $response = $kernel->handle($this->request('/anything', ['X-Short-Circuit' => '1']));
        $this->assertSame(['active' => false], json_decode($response->getContent(), true));
    }

    public function test_finally_resets_when_next_throws(): void
    {
        try {
            (new DetectTestingMode())->handle(
                $this->request('/x', [TestingMode::HEADER => self::TOKEN]),
                function () {
                    $this->assertTrue(TestingMode::active());
                    throw new \RuntimeException('downstream failure');
                }
            );
            $this->fail('expected an exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('downstream failure', $e->getMessage());
        }

        $this->assertFalse(TestingMode::active());
    }

    // 2. Async worker boundaries.

    public function test_stale_worker_state_does_not_reach_an_uninstrumented_mail_job(): void
    {
        MemoryQueue::$jobs = [];
        Queue::extend('memory', fn () => new MemoryQueueConnector());

        InstrumentedNormalJob::dispatch()->onConnection('async');
        UninstrumentedMailJob::dispatch()->onConnection('async');

        // Leaked into the worker process by something earlier.
        TestingMode::activate(self::TOKEN);

        $worker = $this->app->make('queue.worker');
        $options = new WorkerOptions();
        $worker->runNextJob('async', 'default', $options);
        $worker->runNextJob('async', 'default', $options);

        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $this->assertSame([], $messages->last()->getOriginalMessage()->getBcc());
        $this->assertFalse(TestingMode::active());
    }

    public function test_a_sync_job_inside_a_testing_request_keeps_the_request_state(): void
    {
        TestingMode::activate(self::TOKEN);

        UninstrumentedMailJob::dispatch()->onConnection('sync');

        $this->assertTrue(TestingMode::active());
        $this->assertCount(2, Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage()->getBcc());
    }

    // Base URL parsing never throws.

    /** @dataProvider badBaseUrls */
    public function test_an_unparseable_base_url_does_not_throw($url): void
    {
        config()->set('shekel.car', $url);
        TestingMode::activate(self::TOKEN);

        $service = new CarService();

        $this->assertInstanceOf(CarService::class, $service);
    }

    public static function badBaseUrls(): array
    {
        return [['http://:80/api'], ['//'], [null], ['']];
    }

    private function request(string $uri, array $headers): Request
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return Request::create($uri, 'GET', [], [], [], $server);
    }
}

class ShortCircuitProbe
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->hasHeader('X-Short-Circuit')) {
            return response()->json(['active' => TestingMode::active()]);
        }

        return $next($request);
    }
}

class InstrumentedNormalJob implements ShouldQueue
{
    use CapturesTestingMode, Dispatchable, InteractsWithQueue, Queueable;

    public function __construct()
    {
        $this->captureTestingMode();
    }

    public function middleware(): array
    {
        return [new RestoreTestingMode()];
    }

    public function handle(): void
    {
    }
}

class UninstrumentedMailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(): void
    {
        Mail::raw('hello', fn ($m) => $m->to('dealer@example.test')->subject('Test'));
    }
}
