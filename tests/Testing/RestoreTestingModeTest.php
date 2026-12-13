<?php

namespace Shekel\ShekelLib\Tests\Testing;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Crypt;
use Shekel\ShekelLib\Testing\CapturesTestingMode;
use Shekel\ShekelLib\Testing\RestoreTestingMode;
use Shekel\ShekelLib\Testing\TestingMode;

class RestoreTestingModeTest extends TestingModeTestCase
{
    public static array $observed = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::$observed = [];
    }

    public function test_the_token_is_captured_encrypted(): void
    {
        TestingMode::activate(self::TOKEN);
        $job = new ProbeJob('a');
        TestingMode::reset();

        $serialized = serialize($job);
        $this->assertStringNotContainsString(self::TOKEN, $serialized);
        $this->assertNotNull($job->testingModeToken);
        $this->assertSame(self::TOKEN, Crypt::decryptString($job->testingModeToken));
    }

    public function test_nothing_is_captured_when_inactive(): void
    {
        $job = new ProbeJob('a');

        $this->assertNull($job->testingModeToken);
    }

    public function test_two_consecutive_jobs_with_opposite_states(): void
    {
        TestingMode::activate(self::TOKEN);
        $testing = new ProbeJob('testing');
        TestingMode::reset();
        $normal = new ProbeJob('normal');

        $this->runInWorker($testing);
        $this->assertFalse(TestingMode::active());
        $this->runInWorker($normal);
        $this->assertFalse(TestingMode::active());
        $this->runInWorker($testing);

        $this->assertSame([['testing', true], ['normal', false], ['testing', true]], self::$observed);
        $this->assertFalse(TestingMode::active());
    }

    public function test_a_throwing_job_still_resets(): void
    {
        TestingMode::activate(self::TOKEN);
        $failing = new ProbeJob('failing', true);
        TestingMode::reset();
        $normal = new ProbeJob('normal');

        try {
            $this->runInWorker($failing);
            $this->fail('expected the job to throw');
        } catch (\RuntimeException $e) {
            $this->assertSame('job failed', $e->getMessage());
        }
        $this->assertFalse(TestingMode::active());

        $this->runInWorker($normal);

        $this->assertSame([['failing', true], ['normal', false]], self::$observed);
    }

    public function test_a_normal_job_resets_a_leftover_state(): void
    {
        $normal = new ProbeJob('normal');
        TestingMode::activate(self::TOKEN); // leftover in the worker

        (new RestoreTestingMode())->handle($normal, fn ($job) => $job->handle());

        $this->assertSame([['normal', false]], self::$observed);
    }

    public function test_a_tampered_payload_stays_off(): void
    {
        $job = new ProbeJob('tampered');
        $job->testingModeToken = 'not-a-ciphertext';

        $this->runInWorker($job);

        $this->assertSame([['tampered', false]], self::$observed);
    }

    public function test_a_token_that_no_longer_matches_stays_off(): void
    {
        TestingMode::activate(self::TOKEN);
        $job = new ProbeJob('rotated');
        TestingMode::reset();
        config()->set('shekel.testing_mode.token_sha256', hash('sha256', 'another-fake-token'));

        $this->runInWorker($job);

        $this->assertSame([['rotated', false]], self::$observed);
    }

    public function test_a_sync_dispatch_inside_a_testing_request_keeps_the_request_state(): void
    {
        TestingMode::activate(self::TOKEN);

        ProbeJob::dispatch('sync');

        $this->assertSame([['sync', true]], self::$observed);
        $this->assertTrue(TestingMode::active());
    }

    public function test_the_job_runs_through_the_queue_with_its_middleware(): void
    {
        TestingMode::activate(self::TOKEN);
        $job = new ProbeJob('queued');
        TestingMode::reset();

        dispatch($job);

        $this->assertSame([['queued', true]], self::$observed);
        $this->assertFalse(TestingMode::active());
    }

    private function runInWorker(ProbeJob $job): void
    {
        // What a worker does: unserialize the payload and run the job's middleware.
        $job = unserialize(serialize($job));
        (new RestoreTestingMode())->handle($job, fn ($job) => $job->handle());
    }
}

class ProbeJob implements ShouldQueue
{
    use CapturesTestingMode, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public string $name, public bool $throw = false)
    {
        $this->captureTestingMode();
    }

    public function middleware(): array
    {
        return [new RestoreTestingMode()];
    }

    public function handle(): void
    {
        RestoreTestingModeTest::$observed[] = [$this->name, TestingMode::active()];
        if ($this->throw) {
            throw new \RuntimeException('job failed');
        }
    }
}
