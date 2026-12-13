<?php

namespace Shekel\ShekelLib\Tests\Testing;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Shekel\ShekelLib\Testing\DetectTestingMode;
use Shekel\ShekelLib\Testing\TestingMode;
use Shekel\ShekelLib\Testing\TestingModeServiceProvider;

class DetectTestingModeTest extends TestingModeTestCase
{
    protected function defineRoutes($router)
    {
        $router->get('/probe', fn () => response()->json([
            'active' => TestingMode::active(),
        ]));
    }

    public function test_it_is_pushed_globally_when_enabled_on_staging(): void
    {
        $this->assertTrue($this->app->make(Kernel::class)->hasMiddleware(DetectTestingMode::class));
    }

    public function test_it_is_not_pushed_in_production(): void
    {
        $kernel = $this->freshKernel();
        config()->set('app.env', 'production');

        (new TestingModeServiceProvider($this->app))->boot();

        $this->assertFalse($kernel->hasMiddleware(DetectTestingMode::class));
    }

    public function test_it_is_not_pushed_when_enabled_is_not_boolean_true(): void
    {
        $kernel = $this->freshKernel();
        config()->set('shekel.testing_mode.enabled', 'true');

        (new TestingModeServiceProvider($this->app))->boot();

        $this->assertFalse($kernel->hasMiddleware(DetectTestingMode::class));
    }

    public function test_a_valid_header_activates_for_the_request_only(): void
    {
        $this->getJson('/probe', [TestingMode::HEADER => self::TOKEN])->assertJson(['active' => true]);

        // terminate() reset it.
        $this->assertFalse(TestingMode::active());
    }

    public function test_a_valid_header_activates_on_dev(): void
    {
        $this->freshKernel();
        config()->set('app.env', 'dev');

        (new TestingModeServiceProvider($this->app))->boot();

        $this->getJson('/probe', [TestingMode::HEADER => self::TOKEN])->assertJson(['active' => true]);
        $this->assertFalse(TestingMode::active());
    }

    public function test_a_wrong_header_does_not_activate(): void
    {
        $this->getJson('/probe', [TestingMode::HEADER => 'wrong-token'])->assertJson(['active' => false]);
    }

    public function test_the_state_is_reset_at_the_start_of_each_request(): void
    {
        // A leftover from an earlier request in the same worker (no terminate ran).
        TestingMode::activate(self::TOKEN);

        $this->getJson('/probe')->assertJson(['active' => false]);
    }

    public function test_terminate_resets(): void
    {
        TestingMode::activate(self::TOKEN);

        (new DetectTestingMode())->terminate(request(), response('ok'));

        $this->assertFalse(TestingMode::active());
    }

    public function test_boot_logs_a_warning_when_enabled(): void
    {
        Log::spy();

        (new TestingModeServiceProvider($this->app))->boot();

        Log::shouldHaveReceived('warning')->once()->withArgs(function ($message) {
            return str_contains($message, 'testing mode') && !str_contains($message, self::TOKEN);
        });
    }

    public function test_boot_logs_nothing_when_off(): void
    {
        config()->set('app.env', 'production');
        Log::spy();

        (new TestingModeServiceProvider($this->app))->boot();

        Log::shouldNotHaveReceived('warning');
    }

    private function freshKernel(): Kernel
    {
        $this->app->forgetInstance(Kernel::class);
        $kernel = $this->app->make(Kernel::class);
        $this->assertFalse($kernel->hasMiddleware(DetectTestingMode::class));

        return $kernel;
    }
}
